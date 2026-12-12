# Sistema de Gestión e Intercambio de Facturas Electrónicas (XML / XSD / JSON / MySQL)

Aplicación en PHP para la recepción, validación estructural (XSD), verificación aritmética, de firma electrónica (SHA-256), receptor autorizado y seguridad (anti-XXE), almacenamiento híbrido (relacional + JSON) en MySQL y transformación/exportación **XML → JSON** de facturas electrónicas.

---

## Estructura del proyecto

```text
sistema-facturas-xml/
├── config/
│   ├── .env                   # Variables de entorno (credenciales MySQL y RIF_EMPRESA_RECEPTORA)
│   └── env.php                # Cargador de variables de entorno desde .env
├── data/                      # Documentos XML de prueba (válidos, límite, inválidos y XXE)
│   ├── factura_valida.xml
│   ├── factura_valida_firmada.xml
│   ├── factura_limite.xml
│   ├── factura_invalida.xml
│   ├── factura_inconsistente.xml
│   └── factura_xxe_invalida.xml
├── output/                    # Archivos JSON exportados y XML válidos subidos (output/uploads/)
├── schemas/
│   └── factura.xsd            # Esquema XML Schema (XSD) de validación
├── sql/
│   ├── schema.sql             # Creación de base de datos y tablas relacionales/JSON
│   └── queries.sql
├── src/
│   └── FacturaProcessor.php   # Motor de validación, persistencia, consultas y exportación JSON
└── index.php                  # Interfaz web principal
```

---

## Requisitos

- **PHP 8.0 o superior** (el proyecto utiliza tipado `mixed`, `str_contains()`, `str_starts_with()`, `str_ends_with()`, funciones flecha y `JSON_THROW_ON_ERROR`).
- **Extensiones de PHP habilitadas**:
  - `pdo` y `pdo_mysql`
  - `dom`, `simplexml` y `libxml`
  - `json`
- **MySQL 5.7 o superior** (requerido para el tipo de dato nativo `JSON` y las funciones `JSON_EXTRACT`, `JSON_UNQUOTE`, `JSON_LENGTH`, `JSON_CONTAINS` y `JSON_OBJECT`, sin depender de versiones recientes ni del operador `->>`).
- **Servidor web** con soporte PHP (Apache/Nginx vía XAMPP, Laragon, WAMP, o el servidor embebido de PHP) y un navegador web moderno (la interfaz en `index.php` carga Tailwind CSS, Google Fonts y Material Symbols vía CDN).
- **Permisos de escritura** en los directorios `output/` y `output/uploads/` para guardar los JSON generados y los archivos XML cargados desde el formulario.

---

## Configuración

### 1. Crear la base de datos y la tabla

Importe el script `sql/schema.sql` en su servidor MySQL. Este crea la base de datos `facturacion_electronica` (`utf8mb4_unicode_ci`) y la tabla `facturas_recibidas`:

### 2. Configurar credenciales de conexión

Cree o edite el archivo `config/.env` con los datos de acceso a su instancia de MySQL y el RIF autorizado de la empresa receptora (cargados por `config/env.php`):

```env
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=facturacion_electronica
DB_USER=root
DB_PASS=
RIF_EMPRESA_RECEPTORA=J-00000000-0
```

---

## Pasos para ejecutar

### Opción 1: Interfaz Web

1. Abra una terminal en la raíz del proyecto (`sistema-facturas-xml`).
2. Inicie el servidor local de PHP:

   ```powershell
   php -S localhost:8000
   ```

3. Abra en su navegador:

   ```text
   http://localhost:8000/index.php
   ```

4. Verifique en el encabezado superior derecho que aparezca el indicador **`MySQL + XSD Activo`**.

---

## Datos de prueba

El directorio `data/` incluye 6 documentos XML diseñados para cubrir casos válidos, límites, errores de esquema, inconsistencias aritméticas y seguridad. Todos pueden ejecutarse mediante los botones de **"2. Pruebas rápidas (casos válidos, inválidos, límite y seguridad)"** en `index.php`:

| Archivo | N° Factura | Escenario | Resultado esperado |
| :--- | :--- | :--- | :--- |
| `data/factura_valida.xml` | `FAC-2026-10003` | Factura estándar en `USD` del proveedor `J-30888777-2` con 2 ítems (`NET-301` con `<descripcion>` y `SUP-110` sin `<descripcion>` opcional), descuento `0.00`, IVA `16.00%` (`160.00`), total `1160.00` y firma `SHA-256`. | **Aceptada**, registrada en MySQL (`facturas_recibidas`) y campo opcional normalizado como `null`. |
| `data/factura_valida_firmada.xml` | `FAC-2026-10002` | Factura en `EUR` del proveedor `J-50222333-4` con 1 ítem (`CLD-500`), descuento `200.00`, IVA `16.00%` (`160.00`), total `1160.00` y bloque `<firmaElectronica>` (`SHA-256`). | **Aceptada**, firma y descuento almacenados en `documento_json`. |
| `data/factura_limite.xml` | `FAC-LIM-00001` | Caso límite mínimo: moneda `VES`, proveedor `V-18456789-0` sin `<descripcion>`, 1 ítem (`MIN-001`), IVA `0.00%`, total mínimo `0.01` y firma `SHA-256`. | **Aceptada** y persistida con campos opcionales nulos. |
| `data/factura_invalida.xml` | `FAC-ERR-XSD-01` | Incumple `schemas/factura.xsd`: moneda `BTC`, RIF `J409998881` sin guiones y `hashDocumento` inválido (`12345abc`). | **Rechazada** en validación XSD con listado de errores por línea. |
| `data/factura_inconsistente.xml` | `FAC-ERR-ARIT-01` | Cumple la estructura XSD (`2 * 200.00 = 400.00`), pero tiene errores matemáticos (`subtotal` `500.00 != 400.00`, `iva` `64.00` y `total` `999.00`). | **Rechazada** por reglas de negocio y consistencia aritmética. |
| `data/factura_xxe_invalida.xml` | `FAC-XXE-001` | Contiene declaración `<!DOCTYPE` y entidad externa `<!ENTITY xxe SYSTEM ...>` (ataque XXE). | **Rechazada por seguridad** antes del parseo XML. |

---

## Demostración de las funciones principales

### 1. Carga, protección XXE, validación XSD y reglas de negocio
- **En la web**: cargue un archivo `.xml` (hasta 2 MB) desde **"1. Recibir factura XML de proveedor"** o pulse cualquier botón en **"2. Pruebas rápidas (casos válidos, inválidos, límite y seguridad)"**. Si el archivo subido es rechazado, se elimina automáticamente de `output/uploads/`.
- **Comportamiento (`FacturaProcessor::procesarArchivoXml` / `procesarXmlString`)**:
  1. Verifica existencia, tamaño (máximo 2 MB) y extensión `.xml` en carga web.
  2. Rechaza cualquier documento con `<!DOCTYPE` o `<!ENTITY`, además de deshabilitar entidades externas y red (`LIBXML_NONET`, `resolveExternals = false`, `substituteEntities = false`).
  3. Valida estructura, tipos de datos, formato de RIF, fechas ISO, monedas (`USD`, `VES`, `EUR`) y firma electrónica contra `schemas/factura.xsd`.
  4. Verifica que el RIF del `<receptor>` coincida con `RIF_EMPRESA_RECEPTORA` configurado en `config/.env`.
  5. Valida que `hashDocumento` sea un hash SHA-256 de 64 caracteres hexadecimales, comprueba la consistencia aritmética (`cantidad * precioUnidad = totalLinea`, suma de líneas `= subtotal`, cálculo de `iva` y `total`) y previene duplicados por clave primaria `(numero_factura, rif_proveedor)` o `hash_documento` único.

### 2. Persistencia híbrida Relacional + JSON en MySQL
- **Tabla `facturas_recibidas`** (`FacturaProcessor::guardarEnMySQL`):
  - Almacena campos estructurados (`numero_factura`, `rif_proveedor`, `fecha_emision`, `moneda`, `subtotal`, `iva`, `total_general`, `hash_documento` y `fecha_registro`) junto a la columna `documento_json` (`JSON`), que guarda la estructura completa normalizada (`metadatos`, `proveedor`, `receptor`, `operaciones[]`, `totales` y `firmaElectronica`).

### 3. Transformación y exportación XML → JSON
- Al procesarse una factura válida, se muestra el JSON estandarizado en el panel **"Resultado de validacion y procesamiento B2B"** (con el botón **Ocultar JSON / Mostrar JSON**).
- Desde la tabla **"3. Consulta 1: Facturas Recibidas en MySQL (Relacional + JSON)"**, el botón **Exportar JSON** (`?descargar_json=<numero_factura>&rif_prov=<rif_proveedor>`) invoca `FacturaProcessor::exportarJsonFactura()`, guarda `output/<numero_factura>_<rif_proveedor>.json` y permite descargarlo.

### 4. Consultas relacionales y semiestructuradas JSON
- **Listado general (`FacturaProcessor::listarFacturas`)**:
  - Consulta ordenada por `fecha_registro DESC` con límite configurable (`10`, `20`, `50`, `100`), extrayendo desde `documento_json` el nombre del proveedor, cantidad de operaciones (`JSON_LENGTH`) y descuento (`JSON_UNQUOTE(JSON_EXTRACT(...))`).
- **Inspector documental (`?ver_num=<numero_factura>&ver_rif=<rif_proveedor>`)**:
  - Al pulsar **Inspeccionar** en una fila, decodifica `documento_json` para mostrar el receptor, firmante, tabla de `operaciones[]` (incluyendo descripciones opcionales) y el contenido íntegro del JSON.
- **Búsqueda en JSON por código de operación (`FacturaProcessor::buscarPorCodigoOperacion`)**:
  - El panel **"4. Consulta 2: Busqueda en JSON por Codigo de Operacion (`JSON_CONTAINS`)"** filtra facturas dentro del arreglo `operaciones[]` usando `JSON_CONTAINS` y `JSON_OBJECT` (ejemplo: buscar `NET-301` o `CLD-500`).
- **Revisión por RIF de proveedor (`FacturaProcessor::buscarPorProveedor`)**:
  - El panel **"5. Consulta 3: Revisión por RIF de Proveedor"** audita todos los comprobantes recibidos de un emisor específico (`WHERE rif_proveedor = :rif`).