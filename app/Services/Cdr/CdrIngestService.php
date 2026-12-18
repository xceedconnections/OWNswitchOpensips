<?php

declare(strict_types=1);

namespace Ownswitch\Services\Cdr;

use Ownswitch\Repositories\CdrRepository;
use Ownswitch\Repositories\IpEndpointRepository;
use Ownswitch\Services\Billing\CarrierBalanceService;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\PrepaidService;
use Ownswitch\Services\Billing\RateResolver;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Settings\SettingsService;
use Ownswitch\Support\CallerIp;
use Ownswitch\Support\DelayedBye;
use Ownswitch\Support\Destination;
use Ownswitch\Support\RoundingMethod;
use PDO;

/**
 * Ingest one CDR: attribute -> rate (customer + carrier via RatingService) -> persist -> settle to ledger.
 * Idempotent on external_cdr_key, so retries and failover duplicates never double charge.
 * Only ANSWERED calls with duration > 0 produce charges; failed failover attempts are stored with 0 charge.
 */
final class CdrIngestService
{
    private const DISPOSITIONS = ['ANSWERED', 'NO_ANSWER', 'BUSY', 'FAILED', 'CANCELLED', 'SUSPENDED'];

    /** @var array<int, string> */
    private array $sipRoundingCache = [];
    /** @var array<int, string> */
    private array $trunkRoundingCache = [];
    /** @var array<int, ?array<string,mixed>> */
    private array $customerCache = [];
    /** @var array<int, ?int> */
    private array $trunkCarrierCache = [];
    /** @var array<int, array{delayed_bye:mixed,delayed_bye_mcd:mixed,delayed_bye_count_buying:mixed}|null> */
    private array $trunkDelayedByeCache = [];

    public function __construct(
        private PDO $pdo,
        private RatingService $rating,
        private RateResolver $resolver,
        private LedgerService $ledger,
        private PrepaidService $prepaid,
        private SettingsService $settings,
        private CdrRepository $cdrs,
    ) {
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{status:string,id?:int,errors?:list<string>,settlement?:string,discrepancy?:bool}
     */
    public function ingest(array $raw, string $sourceSystem = 'api'): array
    {
        $prepared = $this->prepareIngest($raw, $sourceSystem);
        if (($prepared['status'] ?? '') !== 'ready') {
            unset($prepared['plan']);
            return $prepared;
        }
        /** @var array<string,mixed> $plan */
        $plan = $prepared['plan'];
        $out = $this->commitPlans([$plan]);
        return $out[0] ?? ['status' => 'invalid', 'errors' => ['commit failed']];
    }

    /**
     * Rate + build one CDR plan without writing. Same maths as before; used by single ingest and commit batches.
     *
     * @param array<string,mixed> $raw
     * @return array{status:string,id?:int,errors?:list<string>,plan?:array<string,mixed>}
     */
    public function prepareIngest(array $raw, string $sourceSystem = 'api'): array
    {
        [$d, $errors] = $this->validate($raw);
        if ($errors) {
            return ['status' => 'invalid', 'errors' => $errors];
        }
        $key = $sourceSystem . ':' . $d['external_key'];
        $existing = $this->cdrs->findIdByKey($key);
        if ($existing !== null) {
            return ['status' => 'duplicate', 'id' => $existing];
        }

        // --- attribution (never trust a client-supplied customer_id unless the source is internal) ---
        $att = $this->attribute($d, $sourceSystem);
        $customer = $att['customer'];
        $dst = $d['dst_normalized'];

        $durationMs = max(0, (int) ($d['duration_ms'] ?? 0));
        $durationCarrierMs = isset($d['duration_carrier_ms']) ? max(0, (int) $d['duration_carrier_ms']) : null;
        // Connected seconds for I/S: ceil(ms/1000) when ms present (12.01s → 13 → 18 on 12/6).
        $duration = RatingService::connectedSeconds(
            isset($d['duration']) ? (int) $d['duration'] : 0,
            $durationMs > 0 ? $durationMs : null
        );
        $answered = $d['disposition'] === 'ANSWERED' && $duration > 0;
        if (!$answered) {
            $duration = 0;
            $durationMs = 0;
            $durationCarrierMs = null;
        }

        $row = [
            'uuid' => self::uuid(), 'source_system' => $sourceSystem, 'external_cdr_key' => $key, 'sip_call_id' => $d['sip_call_id'],
            'reseller_id' => $customer['reseller_id'] ?? null, 'customer_id' => $customer['id'] ?? null,
            'sip_account_id' => $att['sip_account_id'], 'ip_endpoint_id' => $att['ip_endpoint_id'],
            'src' => $d['src'], 'dst_raw' => $d['dst_raw'], 'dst_normalized' => $dst, 'dst_prefix' => null,
            'plan_prefix' => $d['plan_prefix'] !== '' ? $d['plan_prefix'] : null,
            'carrier_trunk_id' => $d['carrier_trunk_id'], 'carrier_id' => null, 'routing_rule_id' => $d['routing_rule_id'],
            'setup_at' => $d['setup_at'], 'answer_at' => $d['answer_at'], 'end_at' => $d['end_at'],
            'duration_actual' => $duration,
            'duration_ms' => $durationMs > 0 ? $durationMs : null,
            'duration_carrier_ms' => ($durationCarrierMs !== null && $durationCarrierMs > 0) ? $durationCarrierMs : null,
            'duration_billable_customer' => 0, 'duration_billable_carrier' => 0,
            'customer_charge' => '0.000000', 'carrier_cost' => '0.000000', 'customer_connect_fee' => '0.000000',
            'carrier_connect_fee' => '0.000000', 'gross_margin' => '0.000000',
            'sip_response' => $d['sip_response'], 'disposition' => $d['disposition'],
            'direction' => $d['direction'] ?? null,
            'hangup_initiator' => $d['hangup_initiator'] ?? null,
            'hangup_cause' => $d['hangup_cause'] ?? null,
            'failure_reason' => $d['failure_reason'],
            'sip_trace' => $d['sip_trace'] ?? null,
            'source_ip' => $d['source_ip'] ?? null,
            'media_ip' => $this->resolveMediaIp($d),
            'media_policy_requested' => $d['media_policy_requested'], 'media_policy_actual' => $d['media_policy_actual'],
            'codec' => $d['codec'] ?? null,
            'recording_status' => $d['recording_status'], 'settlement_status' => $customer === null ? 'unattributed' : 'no_charge',
            'currency' => $customer['currency'] ?? null, 'is_demo' => 0,
        ];

        $discrepancy = false;
        $callId = $d['sip_call_id'];

        if ($answered && $customer !== null) {
            $ppHint = (string) ($d['plan_prefix'] ?? '');
            $crate = $this->resolver->customer((int) $customer['id'], $dst, $ppHint !== '' ? $ppHint : null, true);
            if ($crate === null) {
                $row['settlement_status'] = 'unrated';   // no matching tariff: flagged for ops, never silently free
            } else {
                if (($row['plan_prefix'] ?? null) === null || $row['plan_prefix'] === '') {
                    $fromRate = preg_replace('/\D+/', '', (string) ($crate['dial_prefix'] ?? '')) ?? '';
                    if ($fromRate !== '') {
                        $row['plan_prefix'] = mb_substr($fromRate, 0, 32);
                    }
                }
                $sipRounding = $this->roundingMethodForSip($att['sip_account_id'] ?? null);
                $c = $this->rating->rate(
                    $crate['rate'],
                    $crate['initial'],
                    $crate['subsequent'],
                    $duration,
                    $crate['connect_fee'],
                    $crate['charge_connect_on_zero'],
                    $crate['min_billable'],
                    (string) ($crate['rate_inter'] ?? $crate['rate']),
                    (int) ($crate['additional_time'] ?? 0),
                    $sipRounding
                );
                $row = array_merge($row, [
                    'dst_prefix' => $crate['prefix'] !== '' ? $crate['prefix'] : null,
                    'customer_rate' => $crate['rate'],
                    'customer_rate_inter' => $c['rate_inter'],
                    'customer_initial' => $crate['initial'],
                    'customer_subsequent' => $crate['subsequent'],
                    'customer_additional_time' => $c['additional_time'],
                    'duration_billable_customer' => $c['billable_seconds'], 'customer_charge' => $c['total'], 'customer_connect_fee' => $c['connect_fee'],
                    'customer_rate_plan_version_id' => $crate['version_id'], 'rating_source' => 'portal:' . $crate['source'],
                    'rated_at' => gmdate('Y-m-d H:i:s.v'), 'settlement_status' => 'settled', 'currency' => $crate['currency'],
                ]);
                $carrierTotal = '0.000000';
                $billDst = (string) ($crate['routed_destination'] ?? $dst);
                if ($billDst === '') {
                    $billDst = $dst;
                }
                if ($d['carrier_trunk_id'] !== null && ($k = $this->resolver->carrier($d['carrier_trunk_id'], $billDst)) !== null) {
                    // Customer sell = actual talk. Buy connected may include Delayed Bye/MCD hold when
                    // “Count Delayed duration in Buying” is on; then provider rate + I/S (e.g. 12/6, 6/6).
                    $carrierFromMs = RatingService::connectedSeconds(
                        isset($d['duration_carrier']) ? (int) $d['duration_carrier'] : null,
                        $durationCarrierMs
                    );
                    if ($carrierFromMs <= 0) {
                        $carrierFromMs = $duration;
                    }
                    $carrierDuration = $this->carrierBuyDuration(
                        $d['carrier_trunk_id'],
                        $duration,
                        $carrierFromMs > $duration ? $carrierFromMs : (isset($d['duration_carrier']) ? (int) $d['duration_carrier'] : null)
                    );
                    $trunkRounding = $this->roundingMethodForTrunk($d['carrier_trunk_id']);
                    $kr = $this->rating->rate(
                        $k['rate'],
                        $k['initial'],
                        $k['subsequent'],
                        $carrierDuration,
                        $k['connect_fee'],
                        false,
                        0,
                        (string) ($k['rate_inter'] ?? $k['rate']),
                        (int) ($k['additional_time'] ?? 0),
                        $trunkRounding
                    );
                    $carrierTotal = $kr['total'];
                    $row = array_merge($row, [
                        'carrier_id' => $k['carrier_id'],
                        'carrier_rate' => $k['rate'],
                        'carrier_rate_inter' => $kr['rate_inter'],
                        'carrier_initial' => $k['initial'],
                        'carrier_subsequent' => $k['subsequent'],
                        'carrier_additional_time' => $kr['additional_time'],
                        'duration_billable_carrier' => $kr['billable_seconds'], 'carrier_cost' => $kr['total'], 'carrier_connect_fee' => $kr['connect_fee'],
                    ]);
                } elseif ($d['carrier_trunk_id'] !== null) {
                    $row['carrier_id'] = $this->carrierOfTrunk($d['carrier_trunk_id']);
                }
                $row['gross_margin'] = $this->rating->margin($c['total'], $carrierTotal);

                if ($d['cgrates_cost'] !== null) {   // reconcile (BILLING_RULES s7): portal formula stays the invoice truth
                    $row['cgrates_cost'] = $d['cgrates_cost'];
                    $tol = $this->settings->get('rating_tolerance', '0.000001') ?? '0.000001';
                    $diff = bcsub($c['total'], $d['cgrates_cost'], 6);
                    $diff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;
                    $discrepancy = bccomp($diff, $tol, 6) > 0;
                    $row['rating_discrepancy'] = $discrepancy ? 1 : 0;
                }
            }
        } elseif ($d['carrier_trunk_id'] !== null) {
            $row['carrier_id'] = $this->carrierOfTrunk($d['carrier_trunk_id']);
        }

        // Always stamp Delay BYE / MCD / Codec / Hangup / Recording on sip_trace once at save.
        $recNote = null;
        $mediaActual = strtolower(trim((string) ($row['media_policy_actual'] ?? $d['media_policy_actual'] ?? '')));
        if ($answered && ($mediaActual === 'record' || ($row['recording_status'] ?? '') === 'pending')) {
            $recDst = trim((string) ($row['dst_normalized'] ?? $d['dst_normalized'] ?? $row['dst_raw'] ?? $d['dst_raw'] ?? ''));
            $recNote = ['status' => 'yes', 'dst' => $recDst];
        }
        $row['sip_trace'] = $this->annotateSipTrace(
            isset($row['sip_trace']) ? (string) $row['sip_trace'] : ($d['sip_trace'] ?? null),
            $duration,
            $d['carrier_trunk_id'] ?? null,
            isset($row['codec']) ? (string) $row['codec'] : ($d['codec'] ?? null),
            isset($row['hangup_initiator']) ? (string) $row['hangup_initiator'] : ($d['hangup_initiator'] ?? null),
            $recNote
        );

        return [
            'status' => 'ready',
            'plan' => [
                'row' => $row,
                'customer' => $customer,
                'call_id' => $callId,
                'key' => $key,
                'discrepancy' => $discrepancy,
                'duration' => $duration,
                'answered' => $answered,
            ],
        ];
    }

    /**
     * Persist one or more prepared CDR plans in a single DB transaction.
     * Same charge/ledger/prepaid/carrier maths as single ingest — only the commit count changes.
     * On failure the whole batch rolls back (worker falls back to one-by-one).
     *
     * @param list<array<string,mixed>> $plans
     * @return list<array{status:string,id?:int,settlement?:string,discrepancy?:bool,errors?:list<string>}>
     */
    public function commitPlans(array $plans): array
    {
        if ($plans === []) {
            return [];
        }

        // Stable lock order: customer then carrier (avoids deadlocks across workers).
        usort($plans, static function (array $a, array $b): int {
            $ca = (int) (($a['customer']['id'] ?? 0));
            $cb = (int) (($b['customer']['id'] ?? 0));
            if ($ca !== $cb) {
                return $ca <=> $cb;
            }
            $va = (int) (($a['row']['carrier_id'] ?? 0));
            $vb = (int) (($b['row']['carrier_id'] ?? 0));
            return $va <=> $vb;
        });

        $carrierBal = new CarrierBalanceService($this->pdo);
        // CREATE TABLE must NOT run inside the batch TX (MySQL DDL implicit-commits and breaks the batch).
        $carrierBal->ensureSchema();
        foreach ($plans as $p) {
            $cid = (int) (($p['row']['carrier_id'] ?? 0));
            if ($cid > 0) {
                $carrierBal->ensureBalanceRow($cid, (string) (($p['row']['currency'] ?? 'USD') ?: 'USD'));
            }
        }
        $allowRefresh = [];
        /** @var list<array{id:int,plan:array<string,mixed>}> $committed */
        $committed = $this->ledger->tx(function () use ($plans, $carrierBal, &$allowRefresh): array {
            $out = [];
            foreach ($plans as $plan) {
                $row = $plan['row'];
                $customer = $plan['customer'];
                $callId = $plan['call_id'] ?? null;
                $key = (string) $plan['key'];

                $id = $this->cdrs->insert($row);
                $balanceChanged = false;
                if ($row['settlement_status'] === 'settled' && $customer !== null && bccomp((string) $row['customer_charge'], '0', 6) > 0) {
                    $posted = $this->ledger->post([
                        'customer_id' => (int) $customer['id'],
                        'reseller_id' => $customer['reseller_id'] !== null ? (int) $customer['reseller_id'] : null,
                        'entry_type' => 'call_charge',
                        'amount' => bcmul((string) $row['customer_charge'], '-1', 6),
                        'currency' => (string) $row['currency'],
                        'cdr_id' => $id,
                        'source_system' => $row['source_system'],
                        'external_ref' => $key,
                        'run_type' => 'customer',
                        'idempotency_key' => 'cdr:' . $key . ':customer',
                        'description' => 'Call ' . $row['dst_normalized'],
                    ]);
                    // Nested post skips allow_calls sync while outer TX is open.
                    if (empty($posted['duplicate'])) {
                        $balanceChanged = true;
                    }
                }
                if ($customer !== null && $callId !== null) {
                    $this->prepaid->release((int) $customer['id'], (string) $callId, 'settled');
                }

                // Provider wallet inside the same TX (CarrierBalanceService is nesting-safe).
                if (
                    ($row['settlement_status'] ?? '') === 'settled'
                    && !empty($row['carrier_id'])
                    && isset($row['carrier_cost'])
                    && bccomp((string) $row['carrier_cost'], '0', 6) > 0
                ) {
                    $carrierBal->chargeCall(
                        (int) $row['carrier_id'],
                        (string) $row['carrier_cost'],
                        $id,
                        $key,
                        (string) ($row['dst_normalized'] ?? ''),
                        (string) ($row['currency'] ?? 'USD')
                    );
                }

                if ($balanceChanged && $customer !== null) {
                    $allowRefresh[(int) $customer['id']] = true;
                }
                $out[] = ['id' => $id, 'plan' => $plan];
            }
            return $out;
        });

        // After commit: push allow_calls for customers that spent (same as single-path ledger post).
        foreach (array_keys($allowRefresh) as $cid) {
            try {
                \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig()
                    ->refreshAllowCallsForCustomer((int) $cid);
            } catch (\Throwable $e) {
                error_log('[ownswitch] allow_calls sync after CDR batch: ' . $e->getMessage());
            }
        }

        $results = [];
        foreach ($committed as $item) {
            $plan = $item['plan'];
            $id = (int) $item['id'];
            $this->afterCommitSideEffects($id, $plan);
            $results[] = [
                'status' => 'ingested',
                'id' => $id,
                'settlement' => (string) ($plan['row']['settlement_status'] ?? ''),
                'discrepancy' => (bool) ($plan['discrepancy'] ?? false),
            ];
        }
        return $results;
    }

    /**
     * Non-money side effects after CDR + ledger are durable.
     *
     * @param array<string,mixed> $plan
     */
    private function afterCommitSideEffects(int $id, array $plan): void
    {
        $row = $plan['row'];
        $customer = $plan['customer'];
        $callId = $plan['call_id'] ?? null;
        $key = (string) $plan['key'];
        $duration = (int) ($plan['duration'] ?? 0);
        $answered = !empty($plan['answered']);

        // Recordings menu log (not a CDR scan): one pending row when media was record.
        if (($row['recording_status'] ?? '') === 'pending' && $customer !== null) {
            try {
                (new \Ownswitch\Services\Media\RecordingService($this->pdo))->enqueuePendingLog([
                    'id' => $id,
                    'uuid' => (string) ($row['uuid'] ?? ''),
                    'external_cdr_key' => $key,
                    'sip_call_id' => (string) ($row['sip_call_id'] ?? $callId ?? ''),
                    'customer_id' => (int) $customer['id'],
                    'reseller_id' => $customer['reseller_id'] ?? null,
                    'duration_actual' => $duration,
                ]);
            } catch (\Throwable $e) {
                error_log('[ownswitch] recording enqueue: ' . $e->getMessage());
            }
        }

        // Attach failover attempt legs (UNO 401 → Peer 200, etc.) to this CDR by Call-ID.
        try {
            $cid = trim((string) ($row['sip_call_id'] ?? $callId ?? ''));
            if ($cid !== '') {
                if ($answered) {
                    // Winning (answered) CDR owns the full attempt path for this Call-ID.
                    $this->pdo->prepare('UPDATE cdr_attempt_legs SET cdr_id = ? WHERE sip_call_id = ?')
                        ->execute([$id, $cid]);
                } else {
                    $this->pdo->prepare(
                        'UPDATE cdr_attempt_legs SET cdr_id = ? WHERE sip_call_id = ? AND cdr_id IS NULL'
                    )->execute([$id, $cid]);
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] attempt leg attach: ' . $e->getMessage());
        }

        // Immediate report apply so Summary/PDD/SIP never miss a call (even if CDR is deleted before cron).
        try {
            (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->pdo))->applyCdrId($id);
        } catch (\Throwable $e) {
            error_log('[ownswitch] report apply on ingest: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{0:array<string,mixed>,1:list<string>}
     */
    private function validate(array $raw): array
    {
        $e = [];
        $key = trim((string) ($raw['external_cdr_key'] ?? $raw['uuid'] ?? ''));
        if ($key === '' || strlen($key) > 150) {
            $e[] = 'external_cdr_key is required (max 150 chars).';
        }
        $disp = strtoupper(trim((string) ($raw['disposition'] ?? 'FAILED')));
        if (!in_array($disp, self::DISPOSITIONS, true)) {
            $e[] = 'disposition must be one of ' . implode(', ', self::DISPOSITIONS);
        }
        $dstRaw = trim((string) ($raw['dst'] ?? ''));
        $dst = Destination::normalize($dstRaw);
        if ($dst === '' || strlen($dst) > 30) {
            $e[] = 'dst is required and must contain digits.';
        }
        $setup = $this->ts($raw['setup_at'] ?? null);
        if ($setup === null) {
            $e[] = 'setup_at must be a valid date-time.';
        }
        $dur = $raw['duration'] ?? 0;
        $durOk = is_int($dur) ? $dur >= 0 : (is_string($dur) && ctype_digit($dur));
        if (!$durOk || (int) $dur > 86400 * 2) {
            $e[] = 'duration must be an integer number of seconds (0..172800).';
        }
        $durMs = $raw['duration_ms'] ?? null;
        $durMsOk = $durMs === null || $durMs === ''
            || (is_int($durMs) && $durMs >= 0)
            || (is_string($durMs) && ctype_digit($durMs));
        if (!$durMsOk || (is_numeric($durMs) && (int) $durMs > 172800000)) {
            $e[] = 'duration_ms must be an integer number of milliseconds (0..172800000).';
        }
        $cg = $raw['cgrates_cost'] ?? null;
        if ($cg !== null && $cg !== '' && !preg_match('/^\d+(\.\d+)?$/', (string) $cg)) {
            $e[] = 'cgrates_cost must be a decimal string.';
        }
        if ($e) {
            return [[], $e];
        }
        $msVal = ($durMs === null || $durMs === '') ? 0 : max(0, min(172800000, (int) $durMs));
        // If only ms was supplied, derive whole-second duration via ceil for I/S.
        $durSec = (int) $dur;
        if ($msVal > 0) {
            $durSec = RatingService::connectedSecondsFromMs($msVal);
        }
        $carrierMsRaw = $raw['duration_carrier_ms'] ?? null;
        $carrierMsVal = null;
        if ($carrierMsRaw !== null && $carrierMsRaw !== '' && is_numeric($carrierMsRaw)) {
            $carrierMsVal = max(0, min(172800000, (int) $carrierMsRaw));
        }
        $str = static fn ($v, int $max) => ($v === null || $v === '') ? null : mb_substr((string) $v, 0, $max);
        return [[
            'external_key' => $key, 'disposition' => $disp, 'dst_raw' => mb_substr($dstRaw, 0, 64), 'dst_normalized' => $dst,
            'src' => $str($raw['src'] ?? null, 64), 'sip_call_id' => $str($raw['sip_call_id'] ?? null, 190),
            'setup_at' => $setup, 'answer_at' => $this->ts($raw['answer_at'] ?? null), 'end_at' => $this->ts($raw['end_at'] ?? null),
            'duration' => $durSec, 'duration_ms' => $msVal,
            'sip_response' => isset($raw['sip_response']) ? (int) $raw['sip_response'] : null,
            'duration_carrier' => isset($raw['duration_carrier']) && is_numeric($raw['duration_carrier'])
                ? max(0, min(172800, (int) $raw['duration_carrier'])) : null,
            'duration_carrier_ms' => $carrierMsVal,
            'failure_reason' => $str($raw['failure_reason'] ?? null, 190),
            'carrier_trunk_id' => isset($raw['carrier_trunk_id']) && $raw['carrier_trunk_id'] !== '' ? (int) $raw['carrier_trunk_id'] : null,
            'routing_rule_id' => isset($raw['routing_rule_id']) && $raw['routing_rule_id'] !== '' ? (int) $raw['routing_rule_id'] : null,
            'username' => $str($raw['username'] ?? null, 64), 'domain' => $str($raw['domain'] ?? null, 128),
            'source_ip' => $str($raw['source_ip'] ?? null, 45),
            'media_ip' => $str($raw['media_ip'] ?? null, 64),
            'customer_id' => isset($raw['customer_id']) ? (int) $raw['customer_id'] : null,
            'cgrates_cost' => ($cg === null || $cg === '') ? null : RatingService::round((string) $cg, 6),
            'media_policy_requested' => $str($raw['media_policy_requested'] ?? null, 16),
            'media_policy_actual' => $str($raw['media_policy_actual'] ?? null, 16),
            'codec' => self::normalizeCodecField($raw['codec'] ?? null),
            'recording_status' => $str($raw['recording_status'] ?? null, 16),
            'direction' => $str($raw['direction'] ?? null, 16),
            'hangup_initiator' => $str($raw['hangup_initiator'] ?? null, 32),
            'hangup_cause' => $str($raw['hangup_cause'] ?? null, 64),
            'sip_trace' => $str($raw['sip_trace'] ?? null, 60000),
            'plan_prefix' => (($pp = preg_replace('/\D+/', '', (string) ($raw['plan_prefix'] ?? ''))) !== null && $pp !== '')
                ? mb_substr($pp, 0, 32) : '',
        ], []];
    }

    private static function normalizeCodecField(mixed $raw): ?string
    {
        $c = \Ownswitch\Support\SipTracePresenter::normalizeCodec(is_scalar($raw) ? (string) $raw : null);
        return $c !== null && $c !== '' ? mb_substr($c, 0, 64) : null;
    }

    /**
     * @param array<string,mixed> $d
     * @return array{customer:?array<string,mixed>,sip_account_id:?int,ip_endpoint_id:?int}
     */
    private function attribute(array $d, string $source): array
    {
        $out = ['customer' => null, 'sip_account_id' => null, 'ip_endpoint_id' => null];
        $customerId = null;
        if ($d['username'] !== null) {
            $st = $this->pdo->prepare('SELECT id, customer_id FROM sip_accounts WHERE username = ?' . ($d['domain'] !== null ? ' AND domain = ?' : '') . ' LIMIT 2');
            $st->execute($d['domain'] !== null ? [$d['username'], $d['domain']] : [$d['username']]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) === 1) {   // ambiguous usernames across domains are NOT guessed
                $out['sip_account_id'] = (int) $rows[0]['id'];
                $customerId = (int) $rows[0]['customer_id'];
            }
            // Case-insensitive fallback (Eyebeam / ACC casing)
            if ($customerId === null) {
                $st = $this->pdo->prepare('SELECT id, customer_id FROM sip_accounts WHERE LOWER(username) = LOWER(?) LIMIT 2');
                $st->execute([$d['username']]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) === 1) {
                    $out['sip_account_id'] = (int) $rows[0]['id'];
                    $customerId = (int) $rows[0]['customer_id'];
                }
            }
        }
        if ($customerId === null && $d['source_ip'] !== null && filter_var($d['source_ip'], FILTER_VALIDATE_IP)) {
            $ep = (new IpEndpointRepository($this->pdo))->findActiveByIp($d['source_ip']);
            if ($ep) {
                $out['ip_endpoint_id'] = (int) $ep['id'];
                $customerId = (int) $ep['customer_id'];
            }
            // Softphone: match OpenSIPS-registered contact IP ? sip_accounts via portal username list later
            if ($customerId === null) {
                $st = $this->pdo->prepare(
                    "SELECT id, customer_id FROM sip_accounts
                     WHERE status = 'active'
                       AND (sip_host = ? OR FIND_IN_SET(?, sip_host) > 0)
                     LIMIT 2"
                );
                $st->execute([$d['source_ip'], $d['source_ip']]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) === 1) {
                    $out['sip_account_id'] = (int) $rows[0]['id'];
                    $customerId = (int) $rows[0]['customer_id'];
                }
            }
            // Dynamic REGISTER (ViciDial): usrloc received/contact IP ? SIP username
            if ($customerId === null) {
                try {
                    $prov = \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig();
                    $u = $prov->enabled() ? $prov->usernameBySourceIp((string) $d['source_ip']) : null;
                    if ($u !== null && $u !== '') {
                        $st = $this->pdo->prepare(
                            "SELECT id, customer_id FROM sip_accounts WHERE status = 'active' AND LOWER(username) = LOWER(?) LIMIT 2"
                        );
                        $st->execute([$u]);
                        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                        if (count($rows) === 1) {
                            $out['sip_account_id'] = (int) $rows[0]['id'];
                            $customerId = (int) $rows[0]['customer_id'];
                        }
                    }
                } catch (\Throwable) {
                }
            }
        }
        // Single-tenant failsafe: exactly one active SIP account on the platform
        $trusted = self::isTrustedCdrSource($source);
        if ($customerId === null && $trusted) {
            $st = $this->pdo->query("SELECT id, customer_id FROM sip_accounts WHERE status = 'active' LIMIT 2");
            $rows = $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
            if (count($rows) === 1) {
                $out['sip_account_id'] = (int) $rows[0]['id'];
                $customerId = (int) $rows[0]['customer_id'];
            }
        }
        if ($customerId === null && $d['customer_id'] !== null && $trusted) {
            $customerId = $d['customer_id'];   // only trusted internal sources may name the customer directly
        }
        if ($customerId !== null) {
            if (!array_key_exists($customerId, $this->customerCache)) {
                $st = $this->pdo->prepare('SELECT id, reseller_id, currency, billing_mode, credit_limit FROM customers WHERE id = ?');
                $st->execute([$customerId]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $this->customerCache[$customerId] = is_array($row) ? $row : null;
            }
            $out['customer'] = $this->customerCache[$customerId];
        }
        return $out;
    }

    private static function isTrustedCdrSource(string $source): bool
    {
        $source = strtolower(trim($source));
        if (in_array($source, ['worker', 'internal', 'seed', 'freeswitch', 'opensips', 'opensips_acc', 'opensips_missed_calls'], true)) {
            return true;
        }
        return str_starts_with($source, 'opensips_');
    }

    private function roundingMethodForSip(mixed $sipAccountId): string
    {
        $id = (int) ($sipAccountId ?? 0);
        if ($id <= 0) {
            return RoundingMethod::EXACT;
        }
        if (isset($this->sipRoundingCache[$id])) {
            return $this->sipRoundingCache[$id];
        }
        try {
            $st = $this->pdo->prepare('SELECT rounding_method FROM sip_accounts WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $v = $st->fetchColumn();
            $method = RoundingMethod::normalize(is_string($v) ? $v : null);
        } catch (\Throwable) {
            $method = RoundingMethod::EXACT;
        }
        $this->sipRoundingCache[$id] = $method;
        return $method;
    }

    private function roundingMethodForTrunk(?int $trunkId): string
    {
        $id = (int) ($trunkId ?? 0);
        if ($id <= 0) {
            return RoundingMethod::EXACT;
        }
        if (isset($this->trunkRoundingCache[$id])) {
            return $this->trunkRoundingCache[$id];
        }
        try {
            $st = $this->pdo->prepare('SELECT rounding_method FROM carrier_trunks WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $v = $st->fetchColumn();
            $method = RoundingMethod::normalize(is_string($v) ? $v : null);
        } catch (\Throwable) {
            $method = RoundingMethod::EXACT;
        }
        $this->trunkRoundingCache[$id] = $method;
        return $method;
    }

    /**
     * Connected seconds fed into carrier buy rating (before provider I/S).
     * Extended only when Delayed Bye/MCD is on AND “Count Delayed duration in Buying” is checked.
     * Prefer ACC duration_carrier when SIP already held the vendor BYE; else MCD/BYE formula.
     * RatingService then applies provider rate + increments (e.g. 12/6 or 6/6).
     */
    private function carrierBuyDuration(int $trunkId, int $actual, ?int $durationCarrier = null): int
    {
        $actual = max(0, $actual);
        if ($trunkId <= 0 || $actual <= 0) {
            return $actual;
        }
        $row = $this->trunkDelayedBye($trunkId);
        if ($row === null) {
            return $actual;
        }
        $extra = DelayedBye::clampSeconds($row['delayed_bye'] ?? 0);
        $mcd = DelayedBye::clampSeconds($row['delayed_bye_mcd'] ?? 0);
        $countBuying = (int) ($row['delayed_bye_count_buying'] ?? 0) === 1;
        if (!DelayedBye::enabled($mcd, $extra) || !$countBuying) {
            return $actual;
        }
        // SIP-held ACC duration (talk < duration) while Count in Buying is on.
        if ($durationCarrier !== null && $durationCarrier > $actual) {
            return max(0, min(172800, $durationCarrier));
        }
        return DelayedBye::carrierDuration($actual, $mcd, $extra, true);
    }

    /** @return array{delayed_bye:mixed,delayed_bye_mcd:mixed,delayed_bye_count_buying:mixed}|null */
    private function trunkDelayedBye(int $trunkId): ?array
    {
        if ($trunkId <= 0) {
            return null;
        }
        if (array_key_exists($trunkId, $this->trunkDelayedByeCache)) {
            return $this->trunkDelayedByeCache[$trunkId];
        }
        try {
            DelayedBye::ensureColumns($this->pdo);
            $st = $this->pdo->prepare(
                'SELECT delayed_bye, delayed_bye_mcd, delayed_bye_count_buying
                 FROM carrier_trunks WHERE id = ? LIMIT 1'
            );
            $st->execute([$trunkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $this->trunkDelayedByeCache[$trunkId] = is_array($row) ? $row : null;
        } catch (\Throwable) {
            $this->trunkDelayedByeCache[$trunkId] = null;
        }
        return $this->trunkDelayedByeCache[$trunkId];
    }

    /**
     * Merge Delay BYE / MCD / Codec / Hangup / Recording into sip_trace once at CDR save.
     * Recording is stamped here — CDR detail must not re-query recordings/SIP Trace for it.
     *
     * @param array{status?:string,dst?:string}|null $recording
     */
    private function annotateSipTrace(
        ?string $trace,
        int $actual,
        ?int $trunkId,
        ?string $codec = null,
        ?string $hangup = null,
        ?array $recording = null
    ): ?string {
        $base = trim((string) $trace);
        // Drop prior annotation lines so corrected values win (single stamp per save).
        $base = trim((string) preg_replace(
            '/(?:^|\n)(?:Delay BYE|Delay MCD|Hold added|Delay applied|Buy uses hold|Codec|Vendor dial|Hangup|Recording):[^\n]*/i',
            '',
            $base
        ));
        $notes = [];
        $codecNorm = self::normalizeCodecField($codec);
        if ($codecNorm === null && $base !== '') {
            $codecNorm = \Ownswitch\Support\SipTracePresenter::codecFromSdp($base);
        }
        if ($codecNorm !== null) {
            $notes[] = 'Codec: ' . $codecNorm;
        }
        $hangLine = \Ownswitch\Support\HangupSide::traceLine($hangup);
        if ($hangLine !== null) {
            $notes[] = $hangLine;
        }
        if (is_array($recording)) {
            $st = strtolower(trim((string) ($recording['status'] ?? 'yes')));
            if ($st === '') {
                $st = 'yes';
            }
            $dst = trim((string) ($recording['dst'] ?? ''));
            $notes[] = 'Recording: ' . $st . ($dst !== '' ? ' · ' . $dst : '');
        }
        if ($trunkId !== null && $trunkId > 0) {
            $trow = $this->trunkDelayedBye($trunkId);
            if (is_array($trow)) {
                $extra = DelayedBye::clampSeconds($trow['delayed_bye'] ?? 0);
                $mcd = DelayedBye::clampSeconds($trow['delayed_bye_mcd'] ?? 0);
                $countBuying = (int) ($trow['delayed_bye_count_buying'] ?? 0) === 1;
                $notes[] = DelayedBye::traceAnnotation($actual, $mcd, $extra, $countBuying);
            }
        }
        if ($notes === []) {
            return $base !== '' ? $base : null;
        }
        $note = implode("\n", $notes);
        if ($base === '') {
            return $note;
        }
        return $base . "\n" . $note;
    }

    private function carrierOfTrunk(int $trunkId): ?int
    {
        if ($trunkId <= 0) {
            return null;
        }
        if (array_key_exists($trunkId, $this->trunkCarrierCache)) {
            return $this->trunkCarrierCache[$trunkId];
        }
        $st = $this->pdo->prepare('SELECT carrier_id FROM carrier_trunks WHERE id = ?');
        $st->execute([$trunkId]);
        $v = $st->fetchColumn();
        $this->trunkCarrierCache[$trunkId] = $v === false ? null : (int) $v;
        return $this->trunkCarrierCache[$trunkId];
    }

    /** Prefer ACC/media_ip; else derive from media policy (direct = signalling IP, relay = switch public IP). */
    private function resolveMediaIp(array $d): ?string
    {
        $pub = trim((string) (\Ownswitch\App::config('app.integrations.opensips.public_ip', '') ?: ''));
        $raw = CallerIp::usable(trim((string) ($d['media_ip'] ?? '')));
        $policy = strtolower(trim((string) ($d['media_policy_actual'] ?? $d['media_policy_requested'] ?? '')));
        $src = CallerIp::usable(trim((string) ($d['source_ip'] ?? '')));
        // Direct/webphone must never keep the switch public IP as media.
        if ($raw !== '' && !($policy === 'direct' && $pub !== '' && $raw === $pub)) {
            return mb_substr($raw, 0, 64);
        }
        if ($policy === 'direct') {
            // 127.0.0.1 is nginx in front of the web dialer, not the user's media address.
            return $src !== '' ? mb_substr($src, 0, 64) : null;
        }
        if (in_array($policy, ['relay', 'record'], true)) {
            return $pub !== '' ? mb_substr($pub, 0, 64) : null;
        }
        return null;
    }

    private function ts(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable((string) $v))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
