# Sistema de Gestión e Intercambio de Facturas Electrónicas (XML / XSD / JSON / MySQL)

Aplicación en PHP para la recepción, validación estructural (XSD), verificación aritmética y de seguridad (anti-XXE), almacenamiento híbrido (relacional + JSON) en MySQL e intercambio bidireccional **XML ↔ JSON** de facturas electrónicas.

---

## Estructura del proyecto

```text
sistema-facturas-xml/
├── config/
│   └── database.php           # Configuración de conexión PDO a MySQL
├── data/                      # Documentos XML de prueba (válidos, límite, inválidos y XXE)
│   ├── factura_valida.xml
│   ├── factura_valida_firmada.xml
│   ├── factura_limite.xml
│   ├── factura_invalida.xml
│   ├── factura_inconsistente.xml
│   └── factura_xxe_invalida.xml
├── output/                    # Archivos JSON exportados y XML subidos (output/uploads/)
├── schemas/
│   └── factura.xsd            # Esquema XML Schema (XSD) de validación
├── sql/
│   ├── schema.sql             # Creación de base de datos y tablas relacionales/JSON
│   └── queries.sql            # Consultas SQL de ejemplo (relacionales, agregadas y JSON)
├── src/
│   └── FacturaProcessor.php   # Motor de validación, persistencia, consultas y exportación
├── tests/
│   └── run_tests.php          # Suite de pruebas automatizadas por CLI
└── index.php                  # Interfaz web principal
```

---

## Requisitos

- **PHP 8.0 o superior** (el proyecto utiliza tipado `mixed`, `str_contains()`, funciones flecha y `JSON_THROW_ON_ERROR`).
- **Extensiones de PHP habilitadas**:
  - `pdo` y `pdo_mysql`
  - `dom`, `simplexml` y `libxml`
  - `json`
- **MySQL 5.7.13 o superior / MySQL 8.0+** (requerido para el tipo de dato nativo `JSON`, el operador `->>` y las funciones `JSON_EXTRACT`, `JSON_UNQUOTE`, `JSON_CONTAINS` y `JSON_QUOTE`).
- **Servidor web** con soporte PHP (Apache/Nginx vía XAMPP, Laragon, WAMP, o el servidor embebido de PHP) y un navegador web moderno (la interfaz en `index.php` carga Tailwind CSS, Google Fonts y Material Symbols vía CDN).
- **Permisos de escritura** en los directorios `output/` y `output/uploads/` para guardar los JSON generados y los archivos XML cargados desde el formulario.

---

## Configuración

### 1. Crear la base de datos y las tablas

Importe el script `sql/schema.sql` en su servidor MySQL. Este crea la base de datos `facturacion_electronica` (`utf8mb4_unicode_ci`) y las tablas `facturas` y `factura_detalles`:


### 2. Configurar credenciales de conexión

Edite el archivo `config/database.php` con los datos de acceso a su instancia de MySQL:

```php
class Database {
    private static string $host = 'host';
    private static string $db   = 'nombre de la base de datos';
    private static string $user = 'usuario';
    private static string $pass = 'contrasena';
    // ...
}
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


### Opción 2: Suite de pruebas automatizadas (CLI)

Para validar todo el ciclo (procesamiento, rechazos, consultas y exportación XML/JSON) desde consola:

```powershell
php tests/run_tests.php
```

El script limpia previamente los registros de prueba (`FAC-2026-0001`, `FAC-2026-0052` y `FAC-2026-LIM-01`), ejecuta todas las verificaciones e imprime cada resultado `[PASS]` / `[FAIL]` junto con el resumen final.

### Opción 3: Consultas SQL directas

Una vez registradas las facturas de prueba, puede ejecutar las consultas de demostración incluidas en `sql/queries.sql`:

```powershell
mysql -u root -p < sql/queries.sql
```

---

## Datos de prueba

El directorio `data/` incluye 6 documentos XML diseñados para cubrir casos válidos, límites, errores de esquema, inconsistencias aritméticas y seguridad. Todos pueden ejecutarse tanto desde `tests/run_tests.php` como mediante los botones de **"Pruebas rápidas de posibles casos"** en `index.php`:

| Archivo | N° Factura | Escenario | Resultado esperado |
| :--- | :--- | :--- | :--- |
| `data/factura_valida.xml` | `FAC-2026-0001` | Factura estándar en `USD` con 2 ítems (`ELEC-101`, `ELEC-205`), descuento `50.00`, IVA `16.00%` y total `2123.96` (sin firma). | **Aceptada**, registrada en MySQL y exportada a `output/FAC-2026-0001.json`. |
| `data/factura_valida_firmada.xml` | `FAC-2026-0052` | Factura en `USD` con bloque `<firmaElectronica>` (`RSA-SHA256`), 2 ítems (`PROD-001`, `SERV-002`) y `<descripcion>` opcional omitida en el segundo ítem. | **Aceptada**, firma almacenada en JSON y campo opcional normalizado como `null`. |
| `data/factura_limite.xml` | `FAC-2026-LIM-01` | Caso límite mínimo: moneda `EUR`, RIFs `V-` y `G-`, sin `<descripcion>` de proveedor ni firma, IVA `0.00%` y total mínimo `0.01`. | **Aceptada** y persistida con campos opcionales nulos. |
| `data/factura_invalida.xml` | `FAC-2026-ERR-01` | Incumple `schemas/factura.xsd`: fecha `06-12-2026`, moneda `COP`, RIF `123456`, cantidad `-2` y `totalLinea` `-50.00`. | **Rechazada** en validación XSD con listado de errores por línea. |
| `data/factura_inconsistente.xml` | `FAC-2026-INC-01` | Cumple la estructura XSD, pero tiene errores matemáticos (`2 * 300.00 != 500.00`, suma de líneas `!= 600.00`, total `650.00 != 696.00`). | **Rechazada** por reglas de negocio y consistencia aritmética. |
| `data/factura_xxe_invalida.xml` | `FAC-2026-XXE-01` | Contiene declaración `<!DOCTYPE` y entidad externa `<!ENTITY xxe SYSTEM ...>` (ataque XXE). | **Rechazada por seguridad** antes del parseo XML. |

---

## Demostración de las funciones principales

### 1. Carga, protección XXE, validación XSD y reglas de negocio
- **En la web**: cargue un archivo `.xml` (hasta 2 MB) desde **"Cargar factura XML de proveedor"** o pulse cualquier botón en **"Pruebas rápidas de posibles casos"**.
- **Comportamiento (`FacturaProcessor::procesar`)**:
  1. Verifica existencia, tamaño (máximo 2 MB) y extensión `.xml` en carga web.
  2. Rechaza cualquier documento con `<!DOCTYPE` o `<!ENTITY`, además de deshabilitar entidades externas y red (`LIBXML_NONET`, `libxml_set_external_entity_loader`).
  3. Valida estructura, tipos de datos, formato de RIF (`[JVEG]-[0-9]{8}-[0-9]`), fechas ISO, monedas (`USD`, `VES`, `EUR`) y hash SHA-256 contra `schemas/factura.xsd`.
  4. Comprueba consistencia aritmética (`cantidad * precioUnidad = totalLinea`, suma de líneas `= subtotal`, `descuento <= subtotal`, cálculo de `iva` y `total`) y previene duplicados por `numero_factura`.

### 2. Persistencia híbrida Relacional + JSON en MySQL
- Dentro de una transacción PDO (`beginTransaction` / `commit` / `rollBack`):
  - **Tabla `facturas`**: almacena campos estructurados (número, fecha, moneda, proveedor, receptor, subtotal, descuento, IVA y total) junto a la columna JSON `datos_adicionales` (`tiene_firma`, objeto `firma_electronica`, `proveedor_descripcion`, `cantidad_items`, `operaciones_con_descripcion`, arreglo `codigos_productos` y `exportado_en`).
  - **Tabla `factura_detalles`**: almacena cada línea vinculada por `factura_id` junto a `atributos_extra` en JSON (`tiene_descripcion_adicional` y `descripcion_adicional`).

### 3. Transformación y exportación XML → JSON
- Al procesarse una factura válida, se genera automáticamente `output/<numero_factura>.json` con estructura estandarizada y se muestra en el panel **"Resultado de validación y procesamiento XML"** (con el botón **Ocultar JSON / Mostrar JSON**).
- Desde la tabla **"Facturas Registradas"**, el botón **JSON** (`?descargar_json=<numero_factura>`) permite descargar el archivo generado.

### 4. Consultas relacionales, agregadas y semiestructuradas JSON
- **Filtros combinados (`FacturaProcessor::listarFacturas`)**:
  - Por moneda (`USD`, `VES`, `EUR`).
  - Por presencia de firma electrónica consultando `JSON_EXTRACT(datos_adicionales, '$.tiene_firma')`.
  - Por código de producto dentro del arreglo JSON usando `JSON_CONTAINS` (ejemplo: buscar `ELEC-101`).
- **Inspector de detalle (`FacturaProcessor::obtenerDetalleFactura`)**:
  - Al pulsar **Detalle** en una fila (`?ver_detalle=<id>`), consulta `facturas` y `factura_detalles`, muestra el resumen de totales, la tabla de operaciones con sus `atributos_extra` JSON y el contenido decodificado de `datos_adicionales`.
- **Consolidado por proveedor y moneda (`FacturaProcessor::resumenPorProveedor`)**:
  - La tabla **"Consulta de Proveedor y Moneda"** agrupa por `proveedor_rif`, `proveedor_nombre` y `moneda` calculando cantidad de facturas y sumatorias de subtotal, descuentos, IVA y total facturado.
- **Búsqueda directa en claves JSON (`FacturaProcessor::buscarPorMetadataJson`)**:
  - El panel **"Búsqueda en JSON"** filtra registros mediante expresiones JSON de MySQL por algoritmo de firma (ej. `RSA-SHA256`) o por texto parcial en la descripción del proveedor (ej. `electrodomesticos` o `soporte`).

### 5. Reconstrucción y exportación MySQL/JSON → XML
- Desde la tabla **"Facturas Registradas"**, el botón **XML** (`?descargar_xml=<id>`) invoca `FacturaProcessor::exportarFacturaXml()`.
- Reconstruye el documento XML completo combinando los datos relacionales de `facturas` y `factura_detalles` con los nodos opcionales (`<descripcion>` y `<firmaElectronica>`) almacenados en JSON, produciendo un XML válido frente a `schemas/factura.xsd`.
