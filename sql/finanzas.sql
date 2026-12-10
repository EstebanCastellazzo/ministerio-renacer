-- =========================================================
-- Panel de Finanzas (solo administradores) — Ministerio Cristiano Renacer
--
-- CÓMO USARLO EN PHPMYADMIN:
--   1) Entrá a phpMyAdmin y seleccioná la base de datos del sitio.
--   2) Pestaña "SQL" > pegá todo este contenido > "Continuar".
--   3) Creá tu usuario administrador (ver docs/FINANZAS.md).
-- =========================================================

-- Personas que pueden entrar al panel.
CREATE TABLE IF NOT EXISTS usuarios (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email          VARCHAR(190) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,          -- generado con password_hash() de PHP, nunca la contraseña en texto
  nombre         VARCHAR(80)  NULL,
  rol            ENUM('admin','miembro') NOT NULL DEFAULT 'miembro',
  creado_en      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Intentos fallidos de ingreso (para frenar a quien pruebe contraseñas).
CREATE TABLE IF NOT EXISTS login_intentos (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip         VARCHAR(45)  NOT NULL,
  creado_en  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ip_fecha (ip, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Servicios que paga la iglesia (luz, gas, internet, etc.).
CREATE TABLE IF NOT EXISTS servicios (
  id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  nombre           VARCHAR(80)      NOT NULL,
  detalle          VARCHAR(80)      NULL,          -- empresa o aclaración (ej: Edesur)
  referencia       VARCHAR(60)      NULL,          -- N° de cliente / referencia de pago
  dia_vencimiento  TINYINT UNSIGNED NOT NULL,      -- día del mes en que suele vencer
  activo           TINYINT(1)       NOT NULL DEFAULT 1,
  creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una fila por servicio y por mes: cuándo vence y cuándo se pagó.
CREATE TABLE IF NOT EXISTS pagos (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  servicio_id  INT UNSIGNED NOT NULL,
  periodo      CHAR(7)      NOT NULL,              -- mes, formato AAAA-MM
  vencimiento  DATE         NOT NULL,
  pagado_en    DATE         NULL,                  -- NULL = todavía sin pagar
  pagado_por   INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_servicio_periodo (servicio_id, periodo),
  KEY idx_periodo (periodo),
  CONSTRAINT fk_pagos_servicio FOREIGN KEY (servicio_id) REFERENCES servicios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dispositivos con "Mantener la sesión iniciada". El panel crea esta tabla solo
-- la primera vez que hace falta; queda acá como referencia.
CREATE TABLE IF NOT EXISTS sesiones_recordadas (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  usuario_id      INT UNSIGNED NOT NULL,
  selector        CHAR(24)     NOT NULL,
  validador_hash  CHAR(64)     NOT NULL,           -- hash del secreto de la cookie, nunca el secreto
  expira          DATETIME     NOT NULL,
  creado_en       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_selector (selector),
  KEY idx_usuario (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lo que sigue lo crea el panel solo la primera vez que hace falta; queda como referencia.

-- Monto de cada servicio en cada mes.
-- ALTER TABLE pagos ADD COLUMN monto DECIMAL(12,2) NULL AFTER vencimiento;

-- Diezmos y ofrendas: físico (por reunión) y Mercado Pago (por transferencia).
CREATE TABLE IF NOT EXISTS ingresos (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  canal        ENUM('fisico','mp') NOT NULL,
  fecha        DATE         NOT NULL,
  tipo         ENUM('diezmo','ofrenda','mision','otro') NOT NULL,   -- otro = sin clasificar
  persona      VARCHAR(80)  NULL,                                   -- NULL = total sin detalle
  monto        DECIMAL(12,2) NOT NULL,
  referencia   VARCHAR(40)  NULL,                                   -- n° de operación de Mercado Pago
  cargado_por  INT UNSIGNED NULL,
  creado_en    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fecha (fecha),
  KEY idx_canal_fecha (canal, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Total anotado en el cuaderno para cada reunión (control contra la suma cargada).
CREATE TABLE IF NOT EXISTS ingresos_dias (
  fecha           DATE          NOT NULL,
  total_cuaderno  DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Facturas leídas de la casilla de email (la tabla completa está en admin/servicios.php).

-- Archivo original de cada factura (foto o PDF) y el texto de sus códigos QR.
-- qr: NULL = todavía no se buscó; '[]' = no trae; si no, lista JSON con lo que dice cada QR.
CREATE TABLE IF NOT EXISTS facturas_archivos (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    servicio_id  INT UNSIGNED NULL,
    periodo      CHAR(7)      NULL,
    recibida_id  INT UNSIGNED NULL,
    tipo         VARCHAR(40)  NOT NULL,
    datos        MEDIUMBLOB   NOT NULL,
    qr           TEXT         NULL,
    creado_en    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_servicio (servicio_id, periodo),
    KEY idx_recibida (recibida_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
