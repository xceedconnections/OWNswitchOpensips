-- 081: PayPal / Stripe online top-ups + payment gateway settings seeds.

CREATE TABLE IF NOT EXISTS online_payment_intents (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id      BIGINT UNSIGNED NOT NULL,
    user_id          BIGINT UNSIGNED NULL,
    provider         VARCHAR(16) NOT NULL,          -- paypal | stripe
    amount           DECIMAL(18,6) NOT NULL,
    currency         CHAR(3) NOT NULL,
    status           VARCHAR(16) NOT NULL DEFAULT 'pending', -- pending | completed | failed | cancelled
    provider_ref     VARCHAR(191) NULL,             -- PayPal order id / Stripe Checkout session id
    idempotency_key  VARCHAR(191) NOT NULL,
    ledger_entry_id  BIGINT UNSIGNED NULL,
    payment_id       BIGINT UNSIGNED NULL,
    meta_json        TEXT NULL,
    created_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    completed_at     DATETIME(3) NULL,
    UNIQUE KEY uq_opi_idem (idempotency_key),
    UNIQUE KEY uq_opi_provider_ref (provider, provider_ref),
    KEY ix_opi_customer (customer_id, created_at),
    KEY ix_opi_status (status, created_at),
    CONSTRAINT fk_opi_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
 ('paypal_enabled', '0'),
 ('paypal_mode', 'sandbox'),
 ('paypal_client_id', ''),
 ('paypal_client_secret', ''),
 ('stripe_enabled', '0'),
 ('stripe_publishable_key', ''),
 ('stripe_secret_key', ''),
 ('stripe_webhook_secret', '');
