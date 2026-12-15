#
# Ownswitch - OpenSIPS 3.6 baseline configuration
# Rendered by deploy/stages/50_opensips.sh from deploy/templates/opensips.cfg.tpl
# Placeholders use the at-at-NAME-at-at form (so OpenSIPS $variables are untouched).
#
# This is a BASELINE signalling + billing script:
#   customer auth (IP allow-list via `address` table group 1, else SIP digest)
#   -> dialog -> CGRateS authorisation/accounting -> RTPengine -> carrier selection (drouting)
# The Ownswitch provisioner may later replace/extend this file; always validate with
#   opensips -c -f /etc/opensips/opensips.cfg
# and keep the previous copy (the installer stores backups in /var/backups/ownswitch-config).
#
# address table groups:  1 = customer trunks (IP auth)   2 = carriers / upstream (inbound)
#

####### Global parameters #########

# NOTICE+ only — INFO spam under Vicidial concurrency saturates journald/CPU on small hosts
log_level=2
xlog_level=2
stderror_enabled=no
syslog_enabled=yes
syslog_facility=LOG_LOCAL0
syslog_name="opensips"

udp_workers=@@OPENSIPS_UDP_WORKERS@@
tcp_workers=@@OPENSIPS_TCP_WORKERS@@
# Advertise socket IPs + every host/IP we know (primary FQDN, public IP, extra local IPs)
auto_aliases=yes
mpath="@@OPENSIPS_MPATH@@"

socket=@@SIP_SOCKET_UDP@@
socket=@@SIP_SOCKET_TCP@@
# WebRTC dialer (nginx proxies wss://host/sip-ws → this socket)
@@OPENSIPS_WS_SOCKET_BLOCK@@
# Primary portal domain + public IP (extra aliases injected by stage 50)
alias="@@OWNSWITCH_DOMAIN@@"
alias="@@PUBLIC_IP@@"
@@OPENSIPS_EXTRA_ALIASES@@

####### Modules #########

loadmodule "db_mysql.so"
loadmodule "proto_udp.so"
loadmodule "proto_tcp.so"
@@OPENSIPS_WS_MODULE_BLOCK@@
loadmodule "signaling.so"
loadmodule "sl.so"

loadmodule "tm.so"
# 5s was too aggressive under dial-helper exec load → Vicidial saw mass 408 as "congestion"
modparam("tm", "fr_timeout", 15)
modparam("tm", "fr_inv_timeout", 60)
modparam("tm", "restart_fr_on_each_reply", 0)
modparam("tm", "onreply_avp_mode", 1)

loadmodule "rr.so"
# append_fromtag=1 required by uac.so uac_auth() restore mode (vendor INVITE digest)
modparam("rr", "append_fromtag", 1)

loadmodule "maxfwd.so"
loadmodule "sipmsgops.so"
# search_body / subst_body for WebRTC SDP cleanup (rtcp-mux inject, strip mid leftovers)
loadmodule "textops.so"
# uri.so removed in OpenSIPS 3.x (helpers live in sipmsgops)
# note: {re.subst} is a core transformation in OpenSIPS 3.x — no re.so module
# async(sleep(...)) for Delayed Bye hold — bundled with opensips base package
loadmodule "cfgutils.so"

# Anti-flood (pike) — injected by stage 50 when pike.so is present
@@OPENSIPS_PIKE_MODULE_BLOCK@@

loadmodule "mi_fifo.so"
modparam("mi_fifo", "fifo_name", "@@OPENSIPS_FIFO@@")
modparam("mi_fifo", "fifo_mode", 0666)
@@OPENSIPS_MI_HTTP_BLOCK@@

loadmodule "auth.so"
loadmodule "auth_db.so"
modparam("auth_db", "db_url", "@@OPENSIPS_DB_URL@@")
# Magnus-style: plaintext password + calculate HA1 using the softphone's realm.
# Domain may be public IP OR any FQDN that resolves here — no Outbound Proxy required.
# (calculate_ha1=0/ha1 forced one fixed realm and broke Domain=IP / alt-FQDN clients.)
modparam("auth_db", "calculate_ha1", 1)
modparam("auth_db", "password_column", "password")
# Load SIP Directmedia / DTMF pass / CallerID mode from subscriber into AVPs
modparam("auth_db", "load_credentials", "$avp(os_media)=media_policy;$avp(os_dtmf)=dtmf_pass;$avp(os_cid_mode)=cid_mode;$avp(os_cid)=rpid;$avp(os_cid_min)=cid_min_len;$avp(os_cid_max)=cid_max_len;$avp(os_allow)=allow_calls;$avp(os_dstfmt)=dst_format;$avp(os_dncid)=dnc_group_id")
# Username-only match (ignore Domain in subscriber row)
modparam("auth_db", "use_domain", 0)

loadmodule "usrloc.so"
# write-through so portal registration status reads opensips.location live
modparam("usrloc", "working_mode_preset", "single-instance-sql-write-through")
modparam("usrloc", "db_url", "@@OPENSIPS_DB_URL@@")
# AOR = username only — Domain=IP and Domain=any-FQDN share the same binding
modparam("usrloc", "use_domain", 0)

loadmodule "registrar.so"
modparam("registrar", "max_contacts", 5)
modparam("registrar", "default_expires", 3600)

@@OPENSIPS_NATHELPER_BLOCK@@

loadmodule "permissions.so"
modparam("permissions", "db_url", "@@OPENSIPS_DB_URL@@")

# dialog MUST be loaded before cgrates
loadmodule "dialog.so"
modparam("dialog", "db_url", "@@OPENSIPS_DB_URL@@")
modparam("dialog", "db_mode", 2)
# hard cap on call length (seconds) - safety net for billing
modparam("dialog", "default_timeout", 7200)
# Detect dead legs (ViciDial hangup without BYE reaching us) and clear zombie "Connected" dialogs.
# 10s/20s flooded 2vCPU hosts at ~60 concurrent (hundreds of keepalives/min). Same zombie cleanup, less often.
modparam("dialog", "options_ping_interval", 60)
# Re-INVITE ping: Asterisk often 200-OKs OPTIONS after hangup; missing re-INVITE drops the dialog
modparam("dialog", "reinvite_ping_interval", 90)
# 0 = drop from MI immediately when terminated (no state-5 ghosts on Calls Online)
modparam("dialog", "delete_delay", 0)
# 1=DID_FALLBACK (default). 0=DID_ONLY needs did= in RR; Vicidial BYEs often miss it.
modparam("dialog", "dlg_match_mode", 1)

# CGRateS SessionS bi-directional JSON-RPC (listen_bijson), loopback only
loadmodule "cgrates.so"
modparam("cgrates", "cgrates_engine", "@@CGR_BIJSON_ADDR@@")

loadmodule "rtpengine.so"
modparam("rtpengine", "rtpengine_sock", "@@RTPENGINE_SOCK@@")

# signalling accounting (backup / reconciliation feed next to CGRateS CDRs)
loadmodule "acc.so"
modparam("acc", "db_url", "@@OPENSIPS_DB_URL@@")
modparam("acc", "early_media", 0)
modparam("acc", "report_cancels", 1)
# OpenSIPS 3.x: extra_fields + $acc_extra(...) — db_extra was removed
# src = SIP username (attribution); cli = presented CallerID; gw = drouting gwid (T{trunkId})
# talk = customer hangup seconds when Delayed Bye holds the carrier BYE (sell uses talk; ACC duration includes hold)
# hang = who ended the call: user (SIP) | trunk (vendor) | timeout | unknown — from $DLG_dir on BYE
modparam("acc", "extra_fields", "db: src->src_user; dst->dst_user; ip->src_ip; cli->cli; gw->gw; talk->talk; pp->pp; codec->codec; hang->hang")

# dynamic routing (carrier selection / failover) - data loaded from the opensips DB
loadmodule "drouting.so"
modparam("drouting", "db_url", "@@OPENSIPS_DB_URL@@")
# OpenSIPS 3.6+: gw_id_avp defaults OFF — enable so ACC can store selected trunk (T{id})
modparam("drouting", "gw_id_avp", "$avp(dr_gw_id)")
# OpenSIPS 3.x: no gw_attrs_avp modparam — pass $avp(dr_gw_attrs) as do_routing() 5th arg
# OPTIONS probing for gateways with probe_mode=1 (portal “Probe gateway”)
modparam("drouting", "probing_interval", 30)
modparam("drouting", "probing_method", "OPTIONS")
modparam("drouting", "probing_from", "sip:probe@@@OWNSWITCH_DOMAIN@@")

# Rate CAP check via portal PHP (opensips-module-exec). Optional — stage/deploy installs when available.
@@OPENSIPS_EXEC_BLOCK@@

# DNC hot-path (cachedb_redis and/or sqlops) — stage injects when modules exist
@@OPENSIPS_DNC_MODULES@@

# DID → SIP user aliases (Ownswitch DID assignments)
@@OPENSIPS_ALIAS_DB_BLOCK@@

# Outbound REGISTER towards providers that require digest registration (Magnus user/pass trunks).
# Optional: package opensips-uac-module. If the .so is missing, comment these two lines.
@@OPENSIPS_UAC_BLOCK@@

####### Routing logic #########

route {
	@@OPENSIPS_PIKE_CHECK_BLOCK@@

	# =====================================================================
	# REGISTER FIRST — never proxy/relay (FQDN DNS to ourselves → 483/500).
	# Must run before Max-Forwards / loose_route / is_myself checks.
	# Accepts Domain = public IP OR any FQDN pointed at this server (no Proxy).
	# =====================================================================
	if (is_method("REGISTER")) {
		# Always local: never DNS-relay REGISTER (fixes Domain FQDN → 483 Too Many Hops)
		# OpenSIPS 3.3+: rewritehost() removed → sethost()
		sethost("@@PUBLIC_IP@@");
		xlog("L_INFO", "REGISTER from=$si port=$sp user=$tU realm=$td ruri=$ru\n");
		# Empty realm: accept Domain=IP or FQDN (Eyebeam + Asterisk/ViciDial). calculate_ha1=1.
		# Fall back to $td challenge only for the WWW-Authenticate realm display.
		if (!www_authorize("", "subscriber")) {
			xlog("L_WARN", "REGISTER auth failed user=$tU realm=$td from=$si\n");
			xlog("L_WARN", "REGISTER unauthorized from=$si\n");
			www_challenge("", "auth");
			exit;
		}
		@@OPENSIPS_NAT_REGISTER_BLOCK@@
		if (!save("location")) {
			xlog("L_ERR", "REGISTER save() failed for $tU\n");
			sl_reply_error();
			exit;
		}
		xlog("L_INFO", "REGISTER OK $tU@$td from $si\n");
		exit;
	}

	if (!mf_process_maxfwd_header(10)) {
		send_reply(483, "Too Many Hops");
		exit;
	}

	# SIP keep-alive / portal Live latency:
	# Empty OPTIONS → local 200. OPTIONS sip:user@us → lookup + relay to contact
	# so SipOptionsProbe(rtt via public IP:5060 + username) measures real UA latency.
	if (is_method("OPTIONS")) {
		if ($rU != NULL && $(rU{s.len}) > 0 && lookup("location")) {
			if (!t_relay()) {
				send_reply(500, "Error");
			}
			exit;
		}
		send_reply(200, "OK");
		exit;
	}

	# ---- in-dialog requests ----
	if (has_totag()) {
		# Absorb DTMF (SIP INFO) when this dialog was created with dtmf_pass=0/no
		if (is_method("INFO") && ($dlg_val(os_dtmf) == "no" || $dlg_val(os_dtmf) == "0")) {
			xlog("L_INFO", "DTMF INFO blocked in-dialog for $fU\n");
			send_reply(200, "OK");
			exit;
		}
		# Vicidial BYE often fails "tight matching" (tag mismatch) → dialog stays Connected.
		# Native fix only: rematch + 1s timeout. Do NOT fork opensips-cli / dlg_list here —
		# that melted 2vCPU hosts under dialer CPS (dozens of Python MI helpers per second).
		# Zombies still clear via options_ping / reinvite_ping below.
		if (is_method("BYE")) {
			route(force_dlg_end_bye);
			route(mark_hangup_side);
		}
		if (loose_route()) {
			# Delayed Bye: hold customer→carrier BYE so vendor CDR meets MCD + extra
			if (is_method("BYE")) {
				route(delayed_bye_hold);
			}
			# WebRTC dialer is bridged via rtpengine (WebRTC↔RTP). Skip only pure direct UDP.
			if (is_method("INVITE|ACK|BYE|UPDATE|PRACK") && $avp(os_media) != "direct") {
				if ($dlg_val(os_webrtc) == "1") {
					rtpengine_manage("replace-session-connection replace-origin ICE=force DTLS=passive SDES-off UDP/TLS/RTP/SAVPF");
				} else if ($avp(os_media) == "record") {
					rtpengine_manage("replace-session-connection replace-origin ICE=remove record-call=yes recording-label=$ci");
				} else {
					rtpengine_manage();
				}
			}
			route(relay);
		} else {
			if (is_method("ACK")) {
				if (t_check_trans()) {
					t_relay();
				}
				exit;
			}
			# BYE without loose_route still ends local dialog tracking
			if (is_method("BYE")) {
				route(mark_hangup_side);
				xlog("L_WARN", "BYE no loose_route ci=$ci from=$si — answered 200, forced dlg end\n");
				send_reply(200, "OK");
				exit;
			}
			send_reply(404, "Not here");
		}
		exit;
	}

	# ---- initial requests ----
	if (is_method("CANCEL")) {
		route(mark_hangup_side);
		if (t_check_trans()) {
			t_relay();
		}
		exit;
	}

	t_check_trans();

	if (!is_method("INVITE|OPTIONS")) {
		send_reply(405, "Method Not Allowed");
		exit;
	}

	# ---- INVITE ----
	# Customer IP ACL → trust source IP. Softphones (Eyebeam) still send digest — we MUST
	# still proxy_authorize so load_credentials fills os_cid_mode / os_dncid / media AVPs.
	# Without that, Softphone Display Name mode never runs (AVPs stay NULL → passthrough).
	# Carrier ACL → deliver only if local AOR exists; else fall through to digest.
	# OpenSIPS 3.6 API: check_source_address(group [, context_info_pvar] [, pattern] [, partition])
	# DO NOT pass $sp/"any" — that is the old 1.x/2.x signature and breaks ACL matching.
	if (check_source_address(1, $avp(os_addr_ctx))) {
		if (is_present_hf("Proxy-Authorization") || is_present_hf("Authorization")) {
			if (proxy_authorize("", "subscriber")) {
				$avp(os_auth_user) = $au;
				consume_credentials();
			} else {
				# Digest may use a Vicidial label that is not the portal SIP user.
				xlog("L_WARN", "IP ACL ok but INVITE digest failed user=$fU from=$si (AVPs may be empty)\n");
				if ($avp(os_addr_ctx) != NULL && $(avp(os_addr_ctx){s.len}) > 4) {
					$avp(os_auth_user) = $(avp(os_addr_ctx){s.select,1,:});
				}
			}
		} else {
			# ViciDial / IP peers: no digest — map address.context_info "sip:user" → billing src.
			# (auth_db load_credentials only runs on proxy_authorize; defaults apply for media/CID.)
			if ($avp(os_addr_ctx) != NULL && $(avp(os_addr_ctx){s.len}) > 4) {
				$avp(os_auth_user) = $(avp(os_addr_ctx){s.select,1,:});
			}
			xlog("L_INFO", "IP ACL peer (no digest) from=$si user=$avp(os_auth_user) fU=$fU ctx=$avp(os_addr_ctx)\n");
		}
		# Shared peer IP (PP 65 vs 66): always pick account by dialled plan prefix.
		route(resolve_shared_ip_user);
	} else {
		if (check_source_address(2, $avp(os_carrier_ctx))) {
			@@OPENSIPS_ALIAS_LOOKUP@@
			if (lookup("location")) {
				route(inbound_from_carrier_deliver);
				exit;
			}
			xlog("L_WARN", "carrier ACL but no AOR for $rU - customer digest path\n");
		}
		# Realm = From domain ($fd): IP or any FQDN; username-only DB lookup
		# Empty realm = accept Domain IP or FQDN (avoids $fd mismatch → 403 Forbidden)
		if (!proxy_authorize("", "subscriber")) {
			# Avoid punctuation immediately after $si / $fU (OpenSIPS xlog parse bug)
			xlog("L_WARN", "INVITE auth failed user=$fU from=$si\n");
			xlog("L_WARN", "INVITE unauthorized from=$si\n");
			proxy_challenge("", "auth");
			exit;
		}
		$avp(os_auth_user) = $au;
		consume_credentials();
	}

	# IP-auth peers: no digest → load dncid/cid/media/allow from portal before gates
	route(load_sip_profile);

	# Wallet / allow_calls is enforced in prepare_customer_dial (after ACC) so N-B CDRs are stored.
	# Do not 402 here — that dropped prepaid-empty calls with no CDR.

	# DID → SIP user (when alias_db is loaded)
	@@OPENSIPS_ALIAS_LOOKUP@@

	# Local extension / SIP-user → registered AOR (username-only; Domain may be IP/FQDN)
	if (lookup("location")) {
		xlog("L_INFO", "local AOR hit for $rU from $fU\n");
		record_route();
		# B=BYE on timeout; P/p=OPTIONS ping caller/callee → drop zombies when peer gone
		create_dialog("BPp");
		route(resolve_os_src);
		route(check_sip_limits);
		$dlg_val(os_dst) = $rU;
		$acc_extra(src) = $dlg_val(os_src);
		$acc_extra(dst) = $rU;
		$acc_extra(cli) = $fU;
		route(set_acc_client_ip);
		if ($avp(os_dtmf) != NULL) {
			$dlg_val(os_dtmf) = $avp(os_dtmf);
		} else {
			$dlg_val(os_dtmf) = "1";
		}
		do_accounting("db", "cdr|missed|failed");
		# Empty media_policy → Settings → Default media policy (rendered at deploy / synced on save)
		if ($avp(os_media) == NULL || $(avp(os_media){s.len}) == 0) {
			# OWN_DEFAULT_MEDIA
			$avp(os_media) = "@@DEFAULT_MEDIA_POLICY@@";
		}
		route(apply_media);
		t_on_reply("handle_reply");
		route(relay);
		exit;
	}

	record_route();
	create_dialog("BPp");
	# Prefer digest auth user — $fU may be presented CallerID (ViciDial)
	route(resolve_os_src);
	# load_sip_profile already ran above (before local-AOR check) — do not fork again
	# Keep customer-dialled digits (pre-rewrite) for logs; rating/DNC use rewritten
	$dlg_val(os_dst_raw) = $rU;
	# Presented CLI starts as From user; apply_sip_cid replaces with display_name / fixed
	$dlg_val(os_cli) = $fU;
	$acc_extra(src) = $dlg_val(os_src);
	$acc_extra(dst) = $rU;
	$acc_extra(cli) = $dlg_val(os_cli);
	route(set_acc_client_ip);
	# Persist DTMF policy for in-dialog INFO filtering (TINYINT 1/0 or legacy yes/no)
	if ($avp(os_dtmf) != NULL) {
		$dlg_val(os_dtmf) = $avp(os_dtmf);
	} else {
		$dlg_val(os_dtmf) = "1";
	}

	# Softphone Display Name / fixed / passthrough — compute os_cli only (no From write yet).
	# Writing From here AND again after routing duplicates From/PAI/RPID because remove_hf()
	# cannot drop headers previously added via append_hf (Infobip 400: Duplicate header 'From').
	$var(cid_write) = "0";
	route(apply_sip_cid);

	# ACC before prepare/DNC rejects → failed CDRs for unrated / blocked / congestion
	# IP-auth dialers often have empty $au — skip CGRateS auth spam/work (portal allow_calls still enforced)
	if ($au != NULL && $(au{s.len}) > 0) {
		if (!cgrates_auth()) {
			xlog("L_WARN", "cgrates_auth failed user=$au to=$rU from=$si (continuing; portal allow_calls enforced)\n");
		} else {
			cgrates_acc("cdr|missed");
		}
	}
	do_accounting("db", "cdr|missed|failed");
	# STRICT MySQL rejects empty string for int talk — arm 0 before any early reject CDR.
	$acc_extra(talk) = 0;

	# One PHP fork: dst rewrite (if mapped) + rate/PP + SIP limits (if set) + SIP CallerID pick (if group)
	# + feature flags so later DNC/CLI/CAP/trunk paths skip when unused.
	# Runs BEFORE apply_media so IP-auth peers get portal media/cid from dial-invite
	# (load_credentials only runs on digest).
	route(prepare_customer_dial);
	$dlg_val(os_dst) = $rU;
	# Defer CallerID-group From write until after routing (same duplicate-From risk).
	$var(cid_write) = "0";
	route(apply_callerid_group);
	$dlg_val(os_cli_user) = $dlg_val(os_cli);

	# Media: subscriber / profile / dial-invite; empty → Settings default
	if ($avp(os_media) == NULL || $(avp(os_media){s.len}) == 0) {
		# OWN_DEFAULT_MEDIA
		$avp(os_media) = "@@DEFAULT_MEDIA_POLICY@@";
	}
	$dlg_val(os_media_req) = $avp(os_media);
	route(apply_media);
	t_on_reply("handle_reply");
	t_on_failure("carrier_failover");

	# SIP-user DNC: block before any trunk/vendor (post-rewrite digits in $rU / os_dst)
	route(check_sip_dnc);

	# do_routing(group) = portal trunk-group id from check_customer_rate
	if ($avp(os_rplan) == NULL || $(avp(os_rplan){s.int}) <= 0) {
		xlog("L_WARN", "no trunk group for $rU user=$dlg_val(os_src)\n");
		$acc_extra(talk) = 0;
		acc_db_request("503 No Route", "acc");
		send_reply(503, "No Route");
		exit;
	}
	if (!do_routing($avp(os_rplan), , , , $avp(dr_gw_attrs))) {
		xlog("L_WARN", "no route for $rU tg=$avp(os_rplan) from $fU - sync trunks/routes\n");
		$acc_extra(talk) = 0;
		acc_db_request("503 No Route", "acc");
		send_reply(503, "No Route");
		exit;
	}

	# Trunk DNC uses rewritten dialled digits ($dlg_val(os_dst)) — before strip
	route(check_dnc);
	route(apply_ruri_strip);
	route(restore_user_cli);
	# Single From/PAI/RPID write for this trunk attempt (group first, then display_name/fixed)
	$var(cid_write) = "1";
	route(apply_callerid_group);
	route(apply_sip_cid);
	route(check_cid_len);
	route(apply_trunk_attrs);
	# One PHP fork per trunk attempt: CAP (if set) + trunk limits (if set) + trunk CallerID (if cidg)
	route(check_trunk_gate);
	route(check_trunk_cid_len);
	# CLI restrict only when this SIP user has restriction lists assigned
	route(check_cli_restriction);
	route(apply_sip_dst_format);
	route(apply_trunk_dst_format);
	route(store_delayed_bye);
	route(acc_cli_gw);
	route(relay);
}

# Persist Delayed Bye / MCD from trunk attrs onto the dialog (seconds; 0 = off)
route[store_delayed_bye] {
	$dlg_val(dbye) = "0";
	$dlg_val(dmcd) = "0";
	if ($avp(dr_gw_attrs) == NULL) {
		return;
	}
	$var(db) = $(avp(dr_gw_attrs){param.value,dbye});
	$var(dm) = $(avp(dr_gw_attrs){param.value,dmcd});
	if ($var(db) != NULL && $(var(db){s.len}) > 0) {
		$dlg_val(dbye) = $var(db);
	}
	if ($var(dm) != NULL && $(var(dm){s.len}) > 0) {
		$dlg_val(dmcd) = $var(dm);
	}
}

# Kept for compatibility if an older include still calls route(force_dlg_end_bye).
# Hot path no longer forks MI helpers — match_dialog + $DLG_timeout=1 is enough.
route[force_dlg_end_bye] {
	match_dialog();
	if ($DLG_timeout != NULL) {
		$DLG_timeout = 1;
	}
}

# Stamp who hung up for ACC/CDR SIP trace: user (SIP) vs trunk (vendor).
# Outbound dialog: downstream BYE = caller/SIP user; upstream BYE = callee/trunk.
# CANCEL before answer is always treated as user side.
route[mark_hangup_side] {
	if ($dlg_val(os_hang) != NULL && $(dlg_val(os_hang){s.len}) > 0) {
		$acc_extra(hang) = $dlg_val(os_hang);
		return;
	}
	if (is_method("CANCEL")) {
		$dlg_val(os_hang) = "user";
		$acc_extra(hang) = "user";
		xlog("L_INFO", "hangup side=user reason=CANCEL ci=$ci\n");
		return;
	}
	if (!is_method("BYE")) {
		return;
	}
	if ($DLG_dir == "downstream") {
		$dlg_val(os_hang) = "user";
	} else if ($DLG_dir == "upstream") {
		$dlg_val(os_hang) = "trunk";
	} else {
		$dlg_val(os_hang) = "unknown";
	}
	$acc_extra(hang) = $dlg_val(os_hang);
	xlog("L_INFO", "hangup side=$dlg_val(os_hang) dir=$DLG_dir ci=$ci\n");
}

# Hold BYE toward the carrier so vendor connected time meets MCD + Delayed Bye.
# Customer softphone already sent BYE (UI ends); we delay relay until hold expires.
# ACC "talk" = real customer seconds; ACC duration includes the hold (carrier CDR match).
route[delayed_bye_hold] {
	if ($DLG_dir != "downstream") {
		return;
	}
	if ($dlg_val(dbye_done) == "1") {
		return;
	}
	$var(extra) = 0;
	$var(mcd) = 0;
	if ($dlg_val(dbye) != NULL && $(dlg_val(dbye){s.len}) > 0) {
		$var(extra) = $(dlg_val(dbye){s.int});
	}
	if ($dlg_val(dmcd) != NULL && $(dlg_val(dmcd){s.len}) > 0) {
		$var(mcd) = $(dlg_val(dmcd){s.int});
	}
	if ($var(extra) <= 0 && $var(mcd) <= 0) {
		return;
	}
	$var(actual) = $DLG_lifetime;
	$var(hold) = $var(extra);
	if ($var(mcd) > $var(actual)) {
		$var(hold) = $var(hold) + ($var(mcd) - $var(actual));
	}
	if ($var(hold) <= 0) {
		return;
	}
	if ($var(hold) > 600) {
		$var(hold) = 600;
	}
	$dlg_val(dbye_done) = "1";
	$dlg_val(os_talk) = $var(actual);
	$acc_extra(talk) = $var(actual);
	xlog("L_INFO", "delayed_bye hold=$var(hold)s actual=$var(actual) mcd=$var(mcd) extra=$var(extra) ci=$ci\n");
	async(sleep($var(hold)), delayed_bye_resume);
	exit;
}

route[delayed_bye_resume] {
	xlog("L_INFO", "delayed_bye resume relaying BYE ci=$ci\n");
	if (is_method("BYE") && $avp(os_media) != "direct") {
		if ($dlg_val(os_webrtc) == "1") {
			rtpengine_manage("replace-session-connection replace-origin ICE=force DTLS=passive SDES-off UDP/TLS/RTP/SAVPF");
		} else {
			rtpengine_manage();
		}
	}
	route(relay);
}

# When several IP-based SIP users share one peer IP (Vicidial), pick the account whose
# customer plan prefix matches the dialled number (longest PP wins: 66 before 6, etc.).
route[resolve_shared_ip_user] {
	$var(ip_out) = NULL;
	if (!exec("/usr/local/sbin/os-dial-ask IPRESOLVE $si $rU", , $var(ip_out))) {
		xlog("L_WARN", "IPRESOLVE exec failed from=$si rU=$rU - keeping ctx user=$avp(os_auth_user)\n");
		return;
	}
	if ($var(ip_out) == NULL || $(var(ip_out){s.len}) < 5) {
		return;
	}
	$var(ip_user) = $(var(ip_out){param.value,user});
	$var(ip_reason) = $(var(ip_out){param.value,reason});
	if ($var(ip_user) != NULL && $(var(ip_user){s.len}) > 0 && !($var(ip_user) =~ "^;")) {
		$avp(os_auth_user) = $var(ip_user);
		xlog("L_INFO", "IPRESOLVE from=$si rU=$rU user=$var(ip_user) reason=$var(ip_reason)\n");
		return;
	}
	if ($var(ip_reason) == "ambiguous") {
		xlog("L_WARN", "IPRESOLVE ambiguous from=$si rU=$rU - dial a plan prefix that matches one shared-IP account\n");
		send_reply(403, "Ambiguous IP peer - dial plan prefix");
		exit;
	}
}

# Resolve SIP account for Live Calls / ACC src / billing.
# Priority: IPRESOLVE/context os_auth_user → digest $au → address context → $fU
route[resolve_os_src] {
	$var(src) = $avp(os_auth_user);
	if ($var(src) == NULL || $(var(src){s.len}) == 0) {
		$var(src) = $au;
	}
	# address.context_info is "sip:username" — use s.select (NOT re.subst with // — // starts a comment!)
	if (($var(src) == NULL || $(var(src){s.len}) == 0)
		&& $avp(os_addr_ctx) != NULL && $(avp(os_addr_ctx){s.len}) > 4) {
		$var(src) = $(avp(os_addr_ctx){s.select,1,:});
	}
	if ($var(src) == NULL || $(var(src){s.len}) == 0) {
		$var(src) = $fU;
	}
	$dlg_val(os_src) = $var(src);
	xlog("L_INFO", "os_src=$dlg_val(os_src) au=$au fU=$fU ctx=$avp(os_addr_ctx) from=$si\n");
}

# Called only after alias+lookup already succeeded for a carrier-sourced INVITE
route[inbound_from_carrier_deliver] {
	record_route();
	create_dialog("BPp");
	route(resolve_os_src);
	$dlg_val(os_dst) = $rU;
	$acc_extra(src) = $dlg_val(os_src);
	$acc_extra(dst) = $rU;
	$acc_extra(cli) = $fU;
	route(set_acc_client_ip);
	do_accounting("db", "cdr|missed|failed");
	$avp(os_media) = "relay";
	route(apply_media);
	t_on_reply("handle_reply");
	route(relay);
}

# Direct = skip RTPengine; Relay = rtpengine_manage(); Record = rtpengine + recording
# dtmf_pass=0/no → strip telephone-event so RFC2833 DTMF is not negotiated
route[apply_media] {
	# Webphone (ws/wss) OR WebRTC SDP: always bridge via rtpengine — browsers send
	# ICE/DTLS/SAVPF which PSTN trunks reject. Policy still honored: record → record-call;
	# direct/relay → bridge only. (True P2P browser↔carrier is impossible.)
	$var(is_webphone) = 0;
	if ($socket_in(proto) == "ws" || $socket_in(proto) == "wss") {
		$var(is_webphone) = 1;
	} else if ($(ru{uri.transport}) == "ws" || $(ru{uri.transport}) == "wss") {
		$var(is_webphone) = 1;
	} else if (has_body("application/sdp") && search_body("a=fingerprint:")) {
		$var(is_webphone) = 1;
	} else if (has_body("application/sdp") && search_body("a=ice-ufrag:")) {
		$var(is_webphone) = 1;
	}
	if ($var(is_webphone) == 1) {
		# AVP backup: onreply must see WebRTC even if dlg_val match is late/missing
		$avp(os_webrtc) = "1";
		$dlg_val(os_webrtc) = "1";
		$var(req_media) = $avp(os_media);
		if ($var(req_media) == NULL || $(var(req_media){s.len}) == 0) {
			$var(req_media) = "relay";
		}
		$dlg_val(os_media_req) = $var(req_media);
		# Mid-dialog / reply must keep engaging rtpengine (not "direct")
		$avp(os_media) = "relay";
		# Offer→PSTN: plain RTP/AVP, no DTLS/ICE; demux RTCP so carriers do not see a=rtcp-mux.
		# Keep a=mid (do not strip) so rtpengine can restore BUNDLE mid on the browser answer.
		if ($var(req_media) == "record") {
			$avp(os_media) = "record";
			xlog("L_NOTICE", "media WebRTC bridge+record proto_in=$socket_in(proto) user=$fU\n");
			rtpengine_manage("replace-session-connection replace-origin ICE=remove DTLS=off RTP/AVP RTCP-mux-demux record-call=yes recording-label=$ci");
			route(webrtc_offer_cleanup);
			return;
		}
		xlog("L_NOTICE", "media WebRTC bridge req=$var(req_media) proto_in=$socket_in(proto) user=$fU\n");
		rtpengine_manage("replace-session-connection replace-origin ICE=remove DTLS=off RTP/AVP RTCP-mux-demux");
		route(webrtc_offer_cleanup);
		return;
	}
	$var(dtmf_flags) = "";
	if ($avp(os_dtmf) == "no" || $avp(os_dtmf) == "0") {
		$var(dtmf_flags) = " codec-strip-telephone-event";
	}
	if ($avp(os_media) == "direct") {
		xlog("L_INFO", "media=direct for $fU (no rtpengine)\n");
		return;
	}
	if ($avp(os_media) == "record") {
		xlog("L_INFO", "media=record for $fU (rtpengine + record)\n");
		rtpengine_manage("replace-session-connection replace-origin ICE=remove record-call=yes recording-label=$ci$var(dtmf_flags)");
		return;
	}
	if ($(var(dtmf_flags){s.len}) > 0) {
		rtpengine_manage("replace-session-connection replace-origin ICE=remove$var(dtmf_flags)");
		return;
	}
	rtpengine_manage("replace-session-connection replace-origin ICE=remove");
}

# Strip WebRTC leftovers from the PSTN-facing offer after rtpengine rewrite.
# Keep a=mid — Chrome BUNDLE answers need the same mid back on the browser leg.
route[webrtc_offer_cleanup] {
	if (!has_body("application/sdp")) {
		return;
	}
	subst_body("/a=end-of-candidates[^\r\n]*[\r\n]//g");
	subst_body("/a=group:[^\r\n]*[\r\n]//g");
	subst_body("/a=msid-semantic:[^\r\n]*[\r\n]//g");
	subst_body("/a=msid:[^\r\n]*[\r\n]//g");
}

# Ensure browser answer SDP is Chrome/JsSIP-safe.
# Offer has BUNDLE+mid+rtcp-mux; rtpengine answers often omit them → Bad Media Description.
route[webrtc_answer_fixup] {
	if (!has_body("application/sdp")) {
		return;
	}
	# Prefer DTLS profile browsers expect
	subst_body("/m=audio ([0-9]+) RTP\/SAVPF/m=audio \1 UDP\/TLS\/RTP\/SAVPF/");
	if (!search_body("a=group:BUNDLE")) {
		# Session-level attribute must come after v=/o=/s= — inject after o=
		subst_body("/(o=[^\r\n]+[\r\n])/\1a=group:BUNDLE 0\r\n/");
	}
	if (!search_body("a=mid:")) {
		subst_body("/(m=audio [^\r\n]+[\r\n])/\1a=mid:0\r\n/");
	}
	if (!search_body("a=rtcp-mux")) {
		subst_body("/(m=audio [^\r\n]+[\r\n])/\1a=rtcp-mux\r\n/");
	}
	if (search_body("a=rtcp-mux") && search_body("a=mid:") && search_body("a=ice-ufrag:")) {
		xlog("L_NOTICE", "WebRTC answer fixup OK code=$rs ci=$ci len=$(rb{s.len})\n");
	} else {
		xlog("L_WARN", "WebRTC answer fixup INCOMPLETE code=$rs ci=$ci len=$(rb{s.len}) (missing mux/mid/ice)\n");
	}
}

# SIP-user CallerID policy (before trunk From override):
#   passthrough  = leave From as ViciDial / Eyebeam sent; still prefer Display digits for CDR
#   fixed        = force portal CallerID (rpid / os_cid)
#   display_name = use Eyebeam/softphone Display Name as From user when it looks like a number
# Eyebeam: From: "12138007000" <sip:owner@host>  →  $fn=display, $fU=owner
# IMPORTANT: append_hf(From) does NOT refresh $fU — store presented CLI in $dlg_val(os_cli)
# so ACC / CDR CallerID is the number, not the SIP username.
route[apply_sip_cid] {
	# Preserve CLI already resolved on an earlier call (before do_accounting).
	# A second call after From rewrite can no longer read Display Name from $fn.
	$var(prior_cli) = $dlg_val(os_cli);
	if ($var(prior_cli) == NULL || $(var(prior_cli){s.len}) == 0 || $var(prior_cli) == $fU
		|| !($var(prior_cli) =~ "^[+0-9]{3,30}$")) {
		$dlg_val(os_cli) = $fU;
		$var(prior_cli) = "";
	}
	$var(mode) = $avp(os_cid_mode);
	$var(user) = $fU;
	$var(dom) = $fd;
	if ($var(dom) == NULL || $(var(dom){s.len}) == 0) {
		$var(dom) = $td;
	}

	# Portal Forced CallerID wins over webphone field / Display Name
	if ($var(mode) == "fixed" && $avp(os_cid) != NULL && $(avp(os_cid){s.len}) > 0) {
		$var(user) = $(avp(os_cid){re.subst,#[^0-9+]##g});
		if ($(var(user){s.len}) >= 3 && ($var(user) =~ "^[+0-9]{3,30}$")) {
			$dlg_val(os_cli) = $var(user);
			$acc_extra(cli) = $var(user);
			if ($var(cid_write) != "1") {
				xlog("L_INFO", "SIP CID fixed portal os_cli=$var(user) (defer From write)\n");
				return;
			}
			if ($dlg_val(os_cid_applied) == "1") {
				xlog("L_INFO", "SIP CID fixed already applied os_cli=$dlg_val(os_cli)\n");
				return;
			}
			remove_hf("From");
			append_hf("From: <sip:$var(user)@$var(dom)>;tag=$ft\r\n");
			remove_hf("P-Asserted-Identity");
			append_hf("P-Asserted-Identity: <sip:$var(user)@$var(dom)>\r\n");
			remove_hf("Remote-Party-ID");
			append_hf("Remote-Party-ID: <sip:$var(user)@$var(dom)>;party=calling;privacy=off;screen=yes\r\n");
			$dlg_val(os_cid_applied) = "1";
			xlog("L_INFO", "SIP CID fixed to sip:$var(user)@$var(dom) os_cli=$dlg_val(os_cli)\n");
			return;
		}
	}

	# Web dialer optional CallerID (display / passthrough) — X-Ownswitch-Cli
	if (is_present_hf("X-Ownswitch-Cli")) {
		$var(web_cli) = $(hdr(X-Ownswitch-Cli){re.subst,#[^0-9+]##g});
		if ($(var(web_cli){s.len}) >= 3 && $(var(web_cli){s.len}) <= 30
			&& ($var(web_cli) =~ "^[+0-9]{3,30}$")) {
			$dlg_val(os_cli) = $var(web_cli);
			$acc_extra(cli) = $var(web_cli);
			$var(user) = $var(web_cli);
			if ($var(cid_write) != "1") {
				xlog("L_INFO", "SIP CID from webphone X-Ownswitch-Cli=$var(web_cli) (defer From write)\n");
				return;
			}
			if ($dlg_val(os_cid_applied) == "1") {
				return;
			}
			remove_hf("From");
			append_hf("From: <sip:$var(user)@$var(dom)>;tag=$ft\r\n");
			remove_hf("P-Asserted-Identity");
			append_hf("P-Asserted-Identity: <sip:$var(user)@$var(dom)>\r\n");
			remove_hf("Remote-Party-ID");
			append_hf("Remote-Party-ID: <sip:$var(user)@$var(dom)>;party=calling;privacy=off;screen=yes\r\n");
			$dlg_val(os_cid_applied) = "1";
			xlog("L_INFO", "SIP CID from webphone X-Ownswitch-Cli=$var(web_cli)\n");
			return;
		}
	}

	# ---- Collect Display Name / CLI digits from every place Eyebeam may put them ----
	$var(dn) = $fn;
	if ($var(dn) == NULL || $(var(dn){s.len}) == 0) {
		$var(dn) = $(hdr(From){nameaddr.name});
	}
	# Raw From: "12138007000" <sip:user@host>  or  12138007000 <sip:user@host>
	if (($var(dn) == NULL || $(var(dn){s.len}) == 0) && is_present_hf("From")) {
		$var(rawf) = $hdr(From);
		if ($var(rawf) =~ "\"[+0-9]{3,30}\"") {
			$var(dn) = $(var(rawf){re.subst,/.*"([+0-9]{3,30})".*/\1/});
		} else if ($var(rawf) =~ "^[+0-9]{3,30}[[:space:]]*<") {
			$var(dn) = $(var(rawf){re.subst,/^([+0-9]{3,30})[[:space:]]*<.*/\1/});
		}
	}
	if ($var(dn) == NULL || $(var(dn){s.len}) == 0) {
		$var(dn) = $(hdr(P-Asserted-Identity){nameaddr.name});
	}
	if ($var(dn) == NULL || $(var(dn){s.len}) == 0) {
		$var(dn) = $(hdr(Remote-Party-ID){nameaddr.name});
	}
	if ($var(dn) == NULL || $(var(dn){s.len}) == 0) {
		$var(dn) = $(hdr(P-Preferred-Identity){nameaddr.name});
	}
	# PAI / RPID / PPI may carry the number as URI user (no display name)
	$var(pai_u) = $(hdr(P-Asserted-Identity){nameaddr.uri}{uri.user});
	$var(rpid_u) = $(hdr(Remote-Party-ID){nameaddr.uri}{uri.user});
	$var(ppi_u) = $(hdr(P-Preferred-Identity){nameaddr.uri}{uri.user});

	$var(dn_digits) = "";
	if ($var(dn) != NULL && $(var(dn){s.len}) > 0) {
		$var(dn_digits) = $(var(dn){re.subst,#[^0-9+]##g});
	}
	if (($var(dn_digits) == NULL || $(var(dn_digits){s.len}) < 3) && $var(pai_u) != NULL) {
		$var(dn_digits) = $(var(pai_u){re.subst,#[^0-9+]##g});
	}
	if (($var(dn_digits) == NULL || $(var(dn_digits){s.len}) < 3) && $var(rpid_u) != NULL) {
		$var(dn_digits) = $(var(rpid_u){re.subst,#[^0-9+]##g});
	}
	if (($var(dn_digits) == NULL || $(var(dn_digits){s.len}) < 3) && $var(ppi_u) != NULL) {
		$var(dn_digits) = $(var(ppi_u){re.subst,#[^0-9+]##g});
	}

	xlog("L_INFO", "SIP CID probe mode='$var(mode)' fn='$fn' dn='$var(dn)' digits='$var(dn_digits)' FromUser=$fU auth=$au\n");

	# AVP missing (IP ACL skipped digest) but Display digits present → Softphone Display Name
	if (($var(mode) == NULL || $(var(mode){s.len}) == 0) && $(var(dn_digits){s.len}) >= 3
		&& $(var(dn_digits){s.len}) <= 30 && !($fU =~ "^[+0-9]{8,30}$")) {
		$var(mode) = "display_name";
		xlog("L_INFO", "SIP CID mode inferred display_name (AVP empty) digits='$var(dn_digits)'\n");
	}

	# Always prefer Display digits for CDR when From user is the SIP username (not a phone)
	if ($(var(dn_digits){s.len}) >= 3 && $(var(dn_digits){s.len}) <= 30
		&& ($var(dn_digits) =~ "^[+0-9]{3,30}$") && !($fU =~ "^[+0-9]{8,30}$")) {
		$dlg_val(os_cli) = $var(dn_digits);
		$acc_extra(cli) = $var(dn_digits);
	}

	if ($var(mode) == NULL || $(var(mode){s.len}) == 0 || $var(mode) == "passthrough") {
		if ($dlg_val(os_cli) =~ "^[+0-9]{3,30}$") {
			xlog("L_INFO", "SIP CID passthrough CDR-cli='$dlg_val(os_cli)' (From user=$fU kept)\n");
		} else {
			xlog("L_INFO", "SIP CID passthrough From=$fU fn='$fn' mode='$var(mode)'\n");
		}
		return;
	}

	if ($var(mode) == "fixed" && $avp(os_cid) != NULL && $(avp(os_cid){s.len}) > 0) {
		$var(user) = $(avp(os_cid){re.subst,#[^0-9+]##g});
	} else if ($var(mode) == "display_name") {
		if ($(var(dn_digits){s.len}) >= 3 && $(var(dn_digits){s.len}) <= 30
			&& ($var(dn_digits) =~ "^[+0-9]{3,30}$")) {
			$var(user) = $var(dn_digits);
		} else if ($(var(prior_cli){s.len}) >= 3 && ($var(prior_cli) =~ "^[+0-9]{3,30}$")) {
			# Re-entry: Display Name gone after prior compute; keep digits for write pass
			$var(user) = $var(prior_cli);
			$dlg_val(os_cli) = $var(prior_cli);
			$acc_extra(cli) = $var(prior_cli);
			if ($var(cid_write) != "1" || $dlg_val(os_cid_applied) == "1") {
				xlog("L_INFO", "SIP CID display_name keep prior os_cli=$var(prior_cli)\n");
				return;
			}
			# Fall through to From write below with $var(user) already set
			xlog("L_INFO", "SIP CID display_name write prior os_cli=$var(prior_cli)\n");
		} else if ($avp(os_cid) != NULL && $(avp(os_cid){s.len}) > 0) {
			# Fallback: portal CallerID number when Eyebeam did not send Display Name on INVITE
			$var(user) = $(avp(os_cid){re.subst,#[^0-9+]##g});
			xlog("L_WARN", "SIP CID display_name missing on INVITE — using portal CallerID '$var(user)'\n");
		} else {
			xlog("L_WARN", "SIP CID display_name empty fn='$fn' dn='$var(dn)' From=$fU — set Eyebeam Display Name to digits\n");
			return;
		}
	} else {
		return;
	}
	$dlg_val(os_cli) = $var(user);
	$acc_extra(cli) = $var(user);
	# Defer header write until post-routing (cid_write=1). Early compute-only pass
	# + a second append produced Duplicate From → carrier 400 Bad Request.
	if ($var(cid_write) != "1") {
		xlog("L_INFO", "SIP CID mode=$var(mode) os_cli=$var(user) (defer From write)\n");
		return;
	}
	if ($dlg_val(os_cid_applied) == "1") {
		xlog("L_INFO", "SIP CID already applied os_cli=$dlg_val(os_cli) — skip re-append\n");
		return;
	}
	remove_hf("From");
	append_hf("From: <sip:$var(user)@$var(dom)>;tag=$ft\r\n");
	remove_hf("P-Asserted-Identity");
	append_hf("P-Asserted-Identity: <sip:$var(user)@$var(dom)>\r\n");
	remove_hf("Remote-Party-ID");
	append_hf("Remote-Party-ID: <sip:$var(user)@$var(dom)>;party=calling;privacy=off;screen=yes\r\n");
	$dlg_val(os_cid_applied) = "1";
	xlog("L_INFO", "SIP CID mode=$var(mode) to sip:$var(user)@$var(dom) os_cli=$dlg_val(os_cli)\n");
}

# Prefer web dialer X-Ownswitch-Client-IP over $si (nginx loopback on ws/wss).
route[set_acc_client_ip] {
	if ($dlg_val(os_cip) != NULL && $(dlg_val(os_cip){s.len}) >= 7) {
		$acc_extra(ip) = $dlg_val(os_cip);
		return;
	}
	if (is_present_hf("X-Ownswitch-Client-IP")) {
		$var(cip) = $(hdr(X-Ownswitch-Client-IP){s.select,0, });
		$var(cip) = $(var(cip){s.select,0,;});
		if ($var(cip) =~ "^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$"
			&& !($var(cip) =~ "^127\.")
			&& $var(cip) != "0.0.0.0") {
			$dlg_val(os_cip) = $var(cip);
			$acc_extra(ip) = $var(cip);
			xlog("L_INFO", "ACC client IP from webphone header=$var(cip) si=$si\n");
			return;
		}
	}
	$acc_extra(ip) = $si;
}

# ACC extras after CID/trunk rewrite: keep SIP user in src, presented CLI in cli, trunk gwid in gw
# Never use $fU for cli after From rewrite — $fU stays as the original SIP username.
route[acc_cli_gw] {
	# talk is INT — never leave as empty string (MySQL 1366 under STRICT)
	if ($acc_extra(talk) == NULL || $(acc_extra(talk){s.len}) == 0) {
		$acc_extra(talk) = 0;
	}
	$acc_extra(src) = $dlg_val(os_src);
	$acc_extra(dst) = $dlg_val(os_dst);
	route(set_acc_client_ip);
	if ($dlg_val(os_pp) != NULL && $(dlg_val(os_pp){s.len}) > 0) {
		$acc_extra(pp) = $dlg_val(os_pp);
	}
	if ($dlg_val(os_cli) != NULL && $(dlg_val(os_cli){s.len}) > 0) {
		$acc_extra(cli) = $dlg_val(os_cli);
	} else {
		$acc_extra(cli) = $fU;
	}
	if ($dlg_val(os_codec) != NULL && $(dlg_val(os_codec){s.len}) > 0) {
		$acc_extra(codec) = $dlg_val(os_codec);
	}
	if ($dlg_val(os_hang) != NULL && $(dlg_val(os_hang){s.len}) > 0) {
		$acc_extra(hang) = $dlg_val(os_hang);
	}
	# Prefer gw_id_avp (gwid like T12); fall back to attrs tid=
	$var(gw) = $avp(dr_gw_id);
	if ($var(gw) == NULL || $(var(gw){s.len}) == 0) {
		$var(gw) = $avp(___dr_gw_id);
	}
	if (($var(gw) == NULL || $(var(gw){s.len}) == 0) && $avp(dr_gw_attrs) != NULL) {
		$var(tid) = $(avp(dr_gw_attrs){param.value,tid});
		if ($var(tid) != NULL && $(var(tid){s.len}) > 0) {
			$var(gw) = "T" + $var(tid);
		}
	}
	# Keep Live Calls trunk column in sync after failover (attrs tid=)
	if ($avp(dr_gw_attrs) != NULL) {
		$var(tid_live) = $(avp(dr_gw_attrs){param.value,tid});
		if ($var(tid_live) != NULL && $(var(tid_live){s.len}) > 0) {
			$dlg_val(tid) = $var(tid_live);
		}
	}
	$acc_extra(gw) = $var(gw);
	xlog("L_INFO", "ACC cli=$acc_extra(cli) sip=$dlg_val(os_src) gw=$var(gw)\n");
}

# Multi remove-prefix (attrs rstrip=22,011,00) — strip tech prefix from RURI before send
route[apply_ruri_strip] {
	if ($avp(dr_gw_attrs) == NULL) {
		return;
	}
	$var(attrs) = $avp(dr_gw_attrs);
	$var(rs) = $(var(attrs){param.value,rstrip});
	if ($var(rs) == NULL || $(var(rs){s.len}) == 0) {
		return;
	}
	$var(rs) = $(var(rs){s.unescape.param});
	$var(i) = 0;
	while ($var(i) < 8) {
		$var(p) = $(var(rs){s.select,$var(i),,});
		if ($var(p) == NULL || $(var(p){s.len}) == 0) {
			break;
		}
		if ($(rU{s.substr,0,$(var(p){s.len})}) == $var(p)) {
			$rU = $(rU{s.substr,$(var(p){s.len}),0});
			xlog("L_INFO", "trunk remove-prefix $var(p) RURI user=$rU\n");
			break;
		}
		$var(i) = $var(i) + 1;
	}
}

# Apply Magnus Fromuser / Fromdomain / CID prefixes from gateway attrs (fu=;fd=;cidadd=;cidrem=)
# When fu= is set it overrides SIP-user CallerID unless the trunk has a CallerID group (cidg=),
# which apply_trunk_callerid forces afterwards onto From, PAI, RPID, and the CDR.
# Start from os_cli (display_name / fixed already applied) — $fU is still the SIP username.
route[apply_trunk_attrs] {
	if ($avp(dr_gw_attrs) == NULL) {
		return;
	}
	$var(attrs) = $avp(dr_gw_attrs);
	$var(fu) = $(var(attrs){param.value,fu});
	$var(fd) = $(var(attrs){param.value,fd});
	$var(cidadd) = $(var(attrs){param.value,cidadd});
	$var(cidrem) = $(var(attrs){param.value,cidrem});
	# Digest for vendor INVITE 401/407 (Register/Invite trunks) → uac_auth AVPs
	# Realm is taken from WWW-Authenticate in failure_route (often "asterisk", not the host).
	$var(au) = $(var(attrs){param.value,au});
	$var(ap) = $(var(attrs){param.value,ap});
	if ($var(au) != NULL && $(var(au){s.len}) > 0 && $var(ap) != NULL && $(var(ap){s.len}) > 0) {
		$avp(auth_username) = $(var(au){s.unescape.param});
		$avp(auth_password) = $(var(ap){s.unescape.param});
	}

	if ($dlg_val(os_cli) != NULL && $(dlg_val(os_cli){s.len}) > 0) {
		$var(user) = $dlg_val(os_cli);
	} else {
		$var(user) = $fU;
	}
	if ($var(cidrem) != NULL && $(var(cidrem){s.len}) > 0) {
		$var(cidrem) = $(var(cidrem){s.unescape.param});
		if ($(var(user){s.substr,0,$(var(cidrem){s.len})}) == $var(cidrem)) {
			$var(user) = $(var(user){s.substr,$(var(cidrem){s.len}),0});
		}
	}
	if ($var(cidadd) != NULL && $(var(cidadd){s.len}) > 0) {
		$var(user) = $(var(cidadd){s.unescape.param}) + $var(user);
	}
	# Presented CLI for CDR / PAI (do not let trunk fu= wipe it)
	$var(cli_out) = $var(user);
	$var(cli_out) = $(var(cli_out){re.subst,#[^0-9A-Za-z+_-]##g});
	# Trunk From user (Register identity) — auth still via uac_auth; keep os_cli as presented CLI
	if ($var(fu) != NULL && $(var(fu){s.len}) > 0) {
		$var(user) = $(var(fu){s.unescape.param});
	}
	# Never send quoted/display junk as SIP user part toward the vendor
	$var(user) = $(var(user){re.subst,#[^0-9A-Za-z+_-]##g});
	$var(dom) = $fd;
	if ($var(fd) != NULL && $(var(fd){s.len}) > 0) {
		$var(dom) = $(var(fd){s.unescape.param});
	}
	# Keep Live Calls trunk id aligned with the gateway we are about to INVITE
	$var(tid_now) = $(var(attrs){param.value,tid});
	if ($var(tid_now) != NULL && $(var(tid_now){s.len}) > 0) {
		$dlg_val(tid) = $var(tid_now);
	}
	if (($var(fu) != NULL && $(var(fu){s.len}) > 0) || ($var(fd) != NULL && $(var(fd){s.len}) > 0)
		|| ($var(cidadd) != NULL && $(var(cidadd){s.len}) > 0) || ($var(cidrem) != NULL && $(var(cidrem){s.len}) > 0)) {
		# Keep CDR CallerID as presented number (webphone / display_name), not trunk auth user
		if ($(var(cli_out){s.len}) >= 3 && ($var(cli_out) =~ "^[+0-9]{3,30}$")) {
			$dlg_val(os_cli) = $var(cli_out);
		}
		remove_hf("From");
		append_hf("From: <sip:$var(user)@$var(dom)>;tag=$ft\r\n");
		# Present real CLI toward vendor (many Asterisk peers honor PAI/RPID)
		if ($(var(cli_out){s.len}) >= 3 && ($var(cli_out) =~ "^[+0-9]{3,30}$")) {
			remove_hf("P-Asserted-Identity");
			append_hf("P-Asserted-Identity: <sip:$var(cli_out)@$var(dom)>\r\n");
			remove_hf("Remote-Party-ID");
			append_hf("Remote-Party-ID: <sip:$var(cli_out)@$var(dom)>;party=calling;privacy=off;screen=yes\r\n");
		} else {
			remove_hf("P-Asserted-Identity");
			append_hf("P-Asserted-Identity: <sip:$var(user)@$var(dom)>\r\n");
		}
		# IP peers: do not advertise the customer's Contact IP toward the vendor
		# (some allow-lists key off Contact / top Via host, not only UDP src).
		if ($var(fd) != NULL && $(var(fd){s.len}) > 0) {
			$var(ct_user) = $var(cli_out);
			if ($(var(ct_user){s.len}) < 3) {
				$var(ct_user) = $var(user);
			}
			remove_hf("Contact");
			append_hf("Contact: <sip:$var(ct_user)@$var(dom):5060>\r\n");
		}
		xlog("L_INFO", "trunk From=sip:$var(user)@$var(dom) presented_cli=$dlg_val(os_cli) tid=$dlg_val(tid)\n");
	} else if ($var(tid_now) != NULL && $(var(tid_now){s.len}) > 0) {
		xlog("L_INFO", "trunk attrs tid=$dlg_val(tid) (no From rewrite)\n");
	}
}

# SIP-user CallerID digit length (from subscriber cid_min_len / cid_max_len)
# Skipped when the chosen trunk has cidg= — that group's CLI replaces the customer CLI.
# Use os_cli (presented CLI) — $fU is still the SIP username after From rewrite.
route[check_cid_len] {
	if ($avp(dr_gw_attrs) != NULL) {
		$var(tcidg_skip) = $(avp(dr_gw_attrs){param.value,cidg});
		if ($var(tcidg_skip) != NULL && $(var(tcidg_skip){s.int}) > 0) {
			return;
		}
	}
	if ($dlg_val(os_cli) != NULL && $(dlg_val(os_cli){s.len}) > 0) {
		$var(clid) = $(dlg_val(os_cli){re.subst,#[^0-9]##g});
	} else {
		$var(clid) = $(fU{re.subst,#[^0-9]##g});
	}
	$var(clen) = $(var(clid){s.len});
	if ($avp(os_cid_min) != NULL && $(avp(os_cid_min){s.int}) > 0 && $var(clen) < $(avp(os_cid_min){s.int})) {
		xlog("L_WARN", "Wrong CallerID Length min user=$au cli=$var(clid) len=$var(clen)\n");
		send_reply(484, "Wrong CallerID Length");
		exit;
	}
	if ($avp(os_cid_max) != NULL && $(avp(os_cid_max){s.int}) > 0 && $var(clen) > $(avp(os_cid_max){s.int})) {
		xlog("L_WARN", "Wrong CallerID Length max user=$au cli=$var(clid) len=$var(clen)\n");
		send_reply(484, "Wrong CallerID Length");
		exit;
	}
}

# Single pre-route PHP fork (bin/dial-invite.php): rewrite + rate/PP + SIP limits + SIP CallerID + flags
@@OPENSIPS_PREPARE_DIAL_ROUTE@@

# Legacy stubs kept for local-AOR / failover compatibility (no-op when prepare already ran)
@@OPENSIPS_DST_REWRITE_ROUTE@@
@@OPENSIPS_CUSTOMER_RATE_ROUTE@@
@@OPENSIPS_SIP_LIMIT_ROUTE@@

# CallerID group: apply dial-invite sip_cid (or pick only when has_usercidg=1)
@@OPENSIPS_CALLERID_ROUTE@@

# Single per-trunk PHP fork (bin/dial-trunk-gate.php): CAP + trunk limits + trunk CallerID
@@OPENSIPS_TRUNK_GATE_ROUTE@@
# Legacy stubs (skip when unused / already handled by trunk gate)
@@OPENSIPS_RATE_CAP_ROUTE@@
@@OPENSIPS_TRUNK_LIMIT_ROUTE@@
@@OPENSIPS_TRUNK_CALLERID_ROUTE@@

# Undo a previous trunk CallerID-group force before the next trunk's rules run.
route[restore_user_cli] {
	if ($dlg_val(os_cli_user) == NULL || $(dlg_val(os_cli_user){s.len}) == 0) {
		return;
	}
	$dlg_val(os_cli) = $dlg_val(os_cli_user);
	$acc_extra(cli) = $dlg_val(os_cli_user);
	if ($dlg_val(os_cli_forced) != "1") {
		return;
	}
	$dlg_val(os_cli_forced) = "0";
	$var(rudom) = $fd;
	if ($var(rudom) == NULL || $(var(rudom){s.len}) == 0) {
		$var(rudom) = $td;
	}
	$var(ru) = $dlg_val(os_cli_user);
	remove_hf("From");
	append_hf("From: <sip:$var(ru)@$var(rudom)>;tag=$ft\r\n");
	remove_hf("P-Asserted-Identity");
	append_hf("P-Asserted-Identity: <sip:$var(ru)@$var(rudom)>\r\n");
	remove_hf("Remote-Party-ID");
	append_hf("Remote-Party-ID: <sip:$var(ru)@$var(rudom)>;party=calling;privacy=off;screen=yes\r\n");
	xlog("L_INFO", "CLI restore baseline=$var(ru) before next trunk\n");
}

# IP-auth SIP profile (dncid/cid/media) when digest load_credentials did not run
@@OPENSIPS_SIP_PROFILE_ROUTE@@

# CLI Restriction lists (Settings → CLI Restriction) — block presented CLI with 403
@@OPENSIPS_CLI_RESTRICT_ROUTE@@

# DNC: Redis SISMEMBER → sqlops dnc_cache → PHP dial-dnc-check.php
@@OPENSIPS_DNC_ROUTE@@

# SIP-user destination format (subscriber.dst_format via load_credentials): plus | digits | as_is
route[apply_sip_dst_format] {
	if ($avp(os_dstfmt) == NULL || $(avp(os_dstfmt){s.len}) == 0 || $avp(os_dstfmt) == "as_is") {
		return;
	}
	$var(d) = $(rU{re.subst,#[^0-9]##g});
	if ($(var(d){s.len}) < 3) {
		return;
	}
	if ($avp(os_dstfmt) == "plus" || $avp(os_dstfmt) == "e164_plus") {
		$rU = "+" + $var(d);
		xlog("L_INFO", "sip dst_format=plus RURI=$rU\n");
		return;
	}
	if ($avp(os_dstfmt) == "digits" || $avp(os_dstfmt) == "e164_digits") {
		$rU = $var(d);
		xlog("L_INFO", "sip dst_format=digits RURI=$rU\n");
	}
}

# Trunk destination format (attrs dstfmt=plus|digits) — applied after SIP user format
route[apply_trunk_dst_format] {
	if ($avp(dr_gw_attrs) == NULL) {
		return;
	}
	$var(df) = $(avp(dr_gw_attrs){param.value,dstfmt});
	if ($var(df) == NULL || $(var(df){s.len}) == 0 || $var(df) == "as_is") {
		return;
	}
	$var(d) = $(rU{re.subst,#[^0-9]##g});
	if ($(var(d){s.len}) < 3) {
		return;
	}
	if ($var(df) == "plus" || $var(df) == "e164_plus") {
		$rU = "+" + $var(d);
		xlog("L_INFO", "trunk dst_format=plus RURI=$rU\n");
		return;
	}
	if ($var(df) == "digits" || $var(df) == "e164_digits") {
		$rU = $var(d);
		xlog("L_INFO", "trunk dst_format=digits RURI=$rU\n");
	}
}

# Trunk attrs cidmin=/cidmax= after From rewrite
route[check_trunk_cid_len] {
	if ($avp(dr_gw_attrs) == NULL) {
		return;
	}
	$var(attrs) = $avp(dr_gw_attrs);
	$var(cmin) = $(var(attrs){param.value,cidmin});
	$var(cmax) = $(var(attrs){param.value,cidmax});
	# Use presented CLI (os_cli) — $fU stays SIP username after From rewrite
	if ($dlg_val(os_cli) != NULL && $(dlg_val(os_cli){s.len}) > 0) {
		$var(clid) = $(dlg_val(os_cli){re.subst,#[^0-9]##g});
	} else {
		$var(clid) = $(fU{re.subst,#[^0-9]##g});
	}
	$var(clen) = $(var(clid){s.len});
	if ($var(cmin) != NULL && $(var(cmin){s.int}) > 0 && $var(clen) < $(var(cmin){s.int})) {
		xlog("L_WARN", "Wrong CallerID Length trunk min len=$var(clen)\n");
		send_reply(484, "Wrong CallerID Length");
		exit;
	}
	if ($var(cmax) != NULL && $(var(cmax){s.int}) > 0 && $var(clen) > $(var(cmax){s.int})) {
		xlog("L_WARN", "Wrong CallerID Length trunk max len=$var(clen)\n");
		send_reply(484, "Wrong CallerID Length");
		exit;
	}
}

route[relay] {
	if (!t_relay()) {
		send_reply(500, "Internal Error");
	}
	exit;
}

# Negotiated audio codec from answer SDP → dlg_val(os_codec) + ACC codec column
route[capture_codec] {
	if ($rs != 200 && $rs != 183 && $rs != 180) {
		return;
	}
	if (!has_body("application/sdp")) {
		return;
	}
	if ($dlg_val(os_codec) != NULL && $(dlg_val(os_codec){s.len}) > 0) {
		$acc_extra(codec) = $dlg_val(os_codec);
		return;
	}
	# Prefer textops search_body (reliable) over re.subst on large SDP bodies
	$var(c) = NULL;
	if (search_body("a=rtpmap:[0-9]+ opus")) {
		$var(c) = "opus";
	} else if (search_body("a=rtpmap:[0-9]+ OPUS")) {
		$var(c) = "opus";
	} else if (search_body("a=rtpmap:[0-9]+ G729") || search_body("m=audio [0-9]+ RTP/AVP 18")) {
		$var(c) = "G729";
	} else if (search_body("a=rtpmap:[0-9]+ PCMU") || search_body("m=audio [0-9]+ RTP/AVP 0")) {
		$var(c) = "PCMU";
	} else if (search_body("a=rtpmap:[0-9]+ PCMA") || search_body("m=audio [0-9]+ RTP/AVP 8")) {
		$var(c) = "PCMA";
	} else if (search_body("a=rtpmap:[0-9]+ GSM")) {
		$var(c) = "GSM";
	} else if (search_body("a=rtpmap:[0-9]+ G722")) {
		$var(c) = "G722";
	} else {
		$var(c) = $(rb{re.subst,/.*?a=rtpmap:[0-9]+ ([A-Za-z0-9\-\.\+]+).*/\1/si});
		if ($var(c) == "telephone-event") {
			$var(c) = $(rb{re.subst,/.*?a=rtpmap:[0-9]+ telephone-event[^\r\n]*[\r\n]+.*?a=rtpmap:[0-9]+ ([A-Za-z0-9\-\.\+]+).*/\1/si});
		}
	}
	if ($var(c) != NULL && $(var(c){s.len}) > 0 && $(var(c){s.len}) < 40 && $var(c) != "telephone-event") {
		$dlg_val(os_codec) = $var(c);
		$acc_extra(codec) = $var(c);
		xlog("L_NOTICE", "codec=$var(c) rs=$rs ci=$ci\n");
	}
}

onreply_route[handle_reply] {
	# Capture negotiated audio codec from answer SDP (ACC + CDR SIP trace)
	route(capture_codec);
	# WebRTC always needs answer rewrite even if portal media_policy was "direct"
	# Prefer AVP (onreply_avp_mode=1) — dlg_val can miss on some early replies.
	if ($avp(os_webrtc) == "1" || $dlg_val(os_webrtc) == "1") {
		if (!has_body("application/sdp")) {
			return;
		}
		xlog("L_NOTICE", "WebRTC answer rewrite code=$rs avp=$avp(os_webrtc) dlg=$dlg_val(os_webrtc) ci=$ci\n");
		# Carrier RTP → browser WebRTC. RTCP-mux-offer is one token (spaces break OpenSIPS flags).
		if (!rtpengine_manage("replace-session-connection replace-origin ICE=force DTLS=passive SDES-off RTCP-mux-offer UDP/TLS/RTP/SAVPF")) {
			xlog("L_WARN", "WebRTC rtpengine answer FAILED code=$rs ci=$ci — browser will reject SDP\n");
		}
		route(webrtc_answer_fixup);
		return;
	}
	if (!has_body("application/sdp") || $avp(os_media) == "direct") {
		return;
	}
	rtpengine_manage("replace-session-connection replace-origin ICE=remove");
}

failure_route[carrier_failover] {
	if (t_was_cancelled()) {
		exit;
	}
	# Vendor digest challenge on INVITE (Register / Invite trunks) — answer once then re-relay.
	# IP peers have no au=/ap=: a 401 means the vendor did not accept our signalling IP
	# (allow-list miss). Do not leave the caller stuck in 100 Trying — failover or 503.
	if (t_check_status("401|407")) {
		if ($avp(os_uac_authed) == NULL) {
			$avp(os_uac_authed) = 1;
			# Realm must come from vendor WWW-/Proxy-Authenticate when auth_realm_avp is configured
			$var(ch) = $(<reply>hdr(WWW-Authenticate));
			if ($var(ch) == NULL || $(var(ch){s.len}) == 0) {
				$var(ch) = $(<reply>hdr(Proxy-Authenticate));
			}
			$avp(auth_realm) = $(var(ch){re.subst,/.*realm="([^"]*)".*/\1/});
			if ($avp(auth_realm) == NULL || $(avp(auth_realm){s.len}) == 0) {
				$avp(auth_realm) = $(var(ch){re.subst,/.*realm=([^,\s]+).*/\1/});
			}
			xlog("L_INFO", "vendor challenge $T_reply_code realm=$avp(auth_realm) user=$avp(auth_username)\n");
			if ($avp(auth_username) != NULL && $(avp(auth_username){s.len}) > 0
				&& $avp(auth_password) != NULL && $(avp(auth_password){s.len}) > 0
				&& uac_auth()) {
				xlog("L_INFO", "uac_auth() after vendor challenge $T_reply_code\n");
				t_on_failure("carrier_failover");
				t_relay();
				exit;
			}
			xlog("L_WARN", "uac_auth() failed after $T_reply_code (missing au=/ap= or realm) — try next trunk\n");
		}
		# IP trunk / missing digest: try next gateway if any (e.g. Peer→UNO).
		# Do not t_reply/send_reply here — that tore dialogs down before Live Calls
		# could show Trying. Caller stays in early/Trying until fr timer / CANCEL.
		# MUST pass gw_attrs pvar (2nd arg) so $avp(dr_gw_attrs) / tid / fd= refresh —
		# otherwise failover keeps the previous trunk's attrs (wrong Contact / Live Calls trunk).
		if (use_next_gw(, $avp(dr_gw_attrs))) {
			$avp(os_uac_authed) = NULL;
			xlog("L_WARN", "failover after vendor $T_reply_code (no digest) trying next trunk attrs=$avp(dr_gw_attrs)\n");
			route(check_dnc);
			route(apply_ruri_strip);
			route(restore_user_cli);
			$dlg_val(os_cid_applied) = "0";
			$var(cid_write) = "1";
			route(apply_callerid_group);
			route(apply_sip_cid);
			route(check_cid_len);
			route(apply_trunk_attrs);
			route(check_trunk_gate);
			route(check_trunk_cid_len);
			route(check_cli_restriction);
			route(apply_sip_dst_format);
			route(apply_trunk_dst_format);
			route(store_delayed_bye);
			route(acc_cli_gw);
			t_on_failure("carrier_failover");
			route(relay);
			exit;
		}
		# Swallow the vendor 401/407. A bare exit forwards the failure to the caller and
		# deletes the dialog — Live Calls then never shows Trying for the last trunk (UNO).
		# 183 keeps an early dialog until fr timer / CANCEL; os_try marks it as Trying in the UI.
		$dlg_val(os_try) = "1";
		xlog("L_WARN", "vendor $T_reply_code with no digest and no next trunk — holding caller in Trying tid=$dlg_val(tid)\n");
		rtpengine_delete();
		t_reply(183, "Session Progress");
		exit;
	}
	# Only fail over on codes from Settings → Failover SIP codes (synced below)
	# @@FAILOVER_SIP_STATUS@@ is replaced at deploy / settings save, e.g. "408|480|486|503"
	if (!t_check_status("@@FAILOVER_SIP_STATUS@@")) {
		xlog("L_INFO", "failover skip: reply $T_reply_code not in failover list\n");
		rtpengine_delete();
		exit;
	}
	xlog("L_WARN", "failover after code=$T_reply_code trying next trunk\n");
	# try next gateway of the selected route (refresh gw attrs for tid / From / Contact)
	if (use_next_gw(, $avp(dr_gw_attrs))) {
		$avp(os_uac_authed) = NULL;
		route(check_dnc);
		route(apply_ruri_strip);
		route(restore_user_cli);
		$dlg_val(os_cid_applied) = "0";
		$var(cid_write) = "1";
		route(apply_callerid_group);
		route(apply_sip_cid);
		route(check_cid_len);
		route(apply_trunk_attrs);
		route(check_trunk_gate);
		route(check_trunk_cid_len);
		route(check_cli_restriction);
		route(apply_sip_dst_format);
		route(apply_trunk_dst_format);
		route(store_delayed_bye);
		route(acc_cli_gw);
		t_on_failure("carrier_failover");
		t_relay();
		exit;
	}
	rtpengine_delete();
}
