# Managed by Ownswitch installer (deploy/stages/30_mysql.sh) - do not edit by hand.
# Rendered from deploy/templates/mysql-ownswitch.cnf.tpl
[mysqld]
# --- network: loopback only. MySQL must never be reachable from outside. ---
bind-address            = 127.0.0.1
mysqlx                  = OFF
local_infile            = OFF

# --- charset / time ---
character-set-server    = utf8mb4
default-time-zone       = '+00:00'

# --- authentication ---
# MySQL 8.4 disables mysql_native_password by default. It is re-enabled ONLY so the
# `opensips` service account (libmariadb client inside OpenSIPS) can authenticate.
# All other accounts use caching_sha2_password. Set MYSQL_OPENSIPS_AUTH_PLUGIN=caching_sha2_password
# and re-run stage 30 to drop this requirement if your OpenSIPS build supports it.
mysql_native_password   = @@MYSQL_NATIVE_PASSWORD_SWITCH@@

# --- capacity ---
# 2000-3000 live calls. Writes arrive at hangup rate, not one connection per call.
# 500 covers the PHP pool plus admin sessions. The 8 GB buffer pool stays ~25% of a
# 32 GB host: leave headroom for OpenSIPS + RTPengine. A 1 GB redo log stops checkpoint
# stalls when many CDRs commit together.
#
# Durability trade-off (single host, daily SQL backups — no replica/PITR):
#   innodb_flush_log_at_trx_commit=2  → redo flushed once/sec (not every commit)
#   skip-log-bin                      → no binary log (biggest write-CPU saver under CDR load)
# CDR worker still rates correctly; OpenSIPS acc can re-queue after a crash.
max_connections         = 500
innodb_buffer_pool_size = @@MYSQL_BUFFER_POOL_MB@@M
innodb_redo_log_capacity = 1G
innodb_flush_log_at_trx_commit = 2
innodb_flush_method     = O_DIRECT
innodb_io_capacity      = 10000
innodb_io_capacity_max  = 20000
innodb_log_buffer_size  = 64M
table_open_cache        = 8000
tmp_table_size          = 64M
max_heap_table_size     = 64M

# No binary log: Settings → Backup SQL dumps are the recovery path (not PITR/replicas).
skip-log-bin
# Allow CREATE TRIGGER / FUNCTION without SUPER (needed for 009_ledger_guard.sql).
log_bin_trust_function_creators = 1