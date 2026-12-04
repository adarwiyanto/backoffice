CREATE TABLE IF NOT EXISTS bo_pay_unit_state (
 payroll_month CHAR(7) NOT NULL, unit_key VARCHAR(24) NOT NULL,
 generation INT UNSIGNED NOT NULL DEFAULT 0, revision INT UNSIGNED NOT NULL DEFAULT 0,
 dirty TINYINT NOT NULL DEFAULT 0, validated_revision INT UNSIGNED NULL, locked TINYINT NOT NULL DEFAULT 0, paid TINYINT NOT NULL DEFAULT 0,
 config_json LONGTEXT NOT NULL, PRIMARY KEY(payroll_month,unit_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bo_pay_unit_revision (
 payroll_month CHAR(7) NOT NULL, unit_key VARCHAR(24) NOT NULL, revision INT UNSIGNED NOT NULL,
 engine VARCHAR(16) NOT NULL, snapshot LONGTEXT NOT NULL, digest CHAR(64) NOT NULL,
 actor INT NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(payroll_month,unit_key,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bo_pay_unit_event (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, payroll_month CHAR(7) NOT NULL,
 unit_key VARCHAR(24) NOT NULL, revision INT UNSIGNED NOT NULL, action_key VARCHAR(24) NOT NULL,
 details LONGTEXT NOT NULL, actor INT NOT NULL, created_at DATETIME NOT NULL,
 KEY period_events(payroll_month,unit_key,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bo_pay_identity_lock (
 payroll_month CHAR(7) NOT NULL, identity_digest CHAR(64) NOT NULL, unit_key VARCHAR(24) NOT NULL,
 PRIMARY KEY(payroll_month,identity_digest)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

