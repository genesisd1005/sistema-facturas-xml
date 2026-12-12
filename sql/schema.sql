CREATE DATABASE IF NOT EXISTS facturacion_electronica
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE facturacion_electronica;

CREATE TABLE IF NOT EXISTS facturas_recibidas (
    -- Identidad natural compuesta
    numero_factura VARCHAR(50) NOT NULL,
    rif_proveedor VARCHAR(15) NOT NULL,

    -- Metadatos estables para filtros y reportes
    fecha_emision DATE NOT NULL,
    moneda CHAR(3) NOT NULL,

    -- Totales estables para agregaciones rapidas (sin campos variables como descuento)
    subtotal DECIMAL(12, 2) NOT NULL,
    iva DECIMAL(12, 2) NOT NULL,
    total_general DECIMAL(12, 2) NOT NULL,

    -- Integridad criptografica y trazabilidad
    hash_documento CHAR(64) NOT NULL UNIQUE,
    fecha_registro TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    -- Persistencia documental completa (incluye variables: descuento, descripciones y operaciones[])
    documento_json JSON NOT NULL,

    PRIMARY KEY (numero_factura, rif_proveedor),
    INDEX idx_fecha_emision (fecha_emision)
) ENGINE=InnoDB;