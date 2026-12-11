# Changelog

## 2026-12-10 — Notificaciones por correo configurables
- Configuración → Configuración de Registro: «Enviar notificaciones por correo» (desactivado por defecto) y «Correo para las notificaciones» (por defecto cristhian@yuju.io).
- Los avisos de token (`check_token.php`), de sincronización (`YujuSyncManager`) y de errores (`sync.php`) usan estos dos ajustes; antes el de token se enviaba siempre al correo de la tienda.
- Nueva plantilla `yuju_sync_notification` (faltaba y ese aviso no podía enviarse).
- Cada tipo de aviso se puede marcar/desmarcar: token, resumen de sincronización, errores del cron y cambio de estado de pedidos (correo de PrestaShop al cliente; con el aviso desactivado el historial se guarda sin enviarlo).

## 2026-12-04 — Buscador en la tabla de productos del cron
- La «Tabla de Productos» de `cron.php` busca por SKU, nombre o ID Yuju (incluye variaciones y atributos) sobre todas las páginas.

## 2026-12-04 — Precio y órdenes solo de la tienda conectada
- `YujuConnectedShop`: el precio enviado a Yuju (sync, auditoría, monitoreo, hooks, Excel) se calcula en la tienda conectada, no en la del contexto.
- Cliente, carrito y orden de Yuju se crean en la tienda conectada.

## 2026-12-04 — Triggers de base de datos para stock y precio; stock solo de la tienda conectada
- `YujuDbTriggers` crea triggers MySQL en `stock_available`, `product_shop`, `product_attribute_shop` y `specific_price` que anotan los cambios en `yuju_db_changes` (también por SQL directo o importadores).
- `cron.php` crea los triggers que falten y envía a Yuju solo las diferencias (`runTriggerChanges`). Interruptor: Configuración → Sincronización → «Triggers de stock y precio» (activado). Si el servidor no permite crear triggers, la instalación continúa y el cron muestra el motivo.
- `YujuShopStock`: todo el stock se lee y se descuenta únicamente en la tienda conectada (sin sumar tiendas). Corregidos la auditoría (sumaba todas las tiendas), el hook de stock (podía enviar el de otra tienda), el detector de cambios, el Excel y el descuento por órdenes.

## 2026-12-04 — Error 403 al descargar reportes de Yuju
- Causa: Yuju entrega la URL antes de terminar de escribir el archivo (unos segundos); mientras no existe, CloudFront/S3 responde 403.
- `YujuReportDownloader` espera y reintenta la misma URL (hasta 60 s). Lo usan el sync de productos, el offer-report, el reporte general y la auditoría.
- El sync de productos recupera la URL de un intento fallido de las últimas 12 h en lugar de pedir otra (que choca con el bloqueo de la API).

## 2026-12-03 — Cron web sin timeout (error 524)
- `cron.php` por URL responde de inmediato y continúa en segundo plano (`YujuCronBackground`). Cada visita muestra el informe de la ejecución anterior (`cache/cron_last_output.php`); mientras hay una en curso, muestra su avance.

## 2026-12-03 — Órdenes a partir de una fecha
- Configuración → Sincronización: «Órdenes a partir de una fecha» (activado por defecto; fecha inicial = 7 días antes de la instalación del módulo).
- Las órdenes de Yuju anteriores a esa fecha no se crean en PrestaShop (resultado `skipped_before_cutoff`). Las ya creadas se siguen actualizando. Sin fecha de creación legible, la orden se procesa.

## 2026-12-02 — Monitoreo de cambios externos (Excel/importadores)
- Nueva opción en Configuración → Sincronización: «Monitoreo de cambios externos» y «Revisar cambios cada N minutos» (5–10080). `cron.php` ejecuta `cron/external_monitor.php` cuando corresponde.
- `YujuExternalChangeMonitor`: toma solo los productos con `date_upd` dentro de la ventana desde la última revisión, compara stock y precio contra `last_sync_data` (último valor enviado a Yuju) y envía únicamente las diferencias en una tarea masiva de ofertas. Respeta «Sincronizar Precios/Stock» y la protección de cambios abruptos de precio (>50%).
- Las tareas quedan en Logs → «Estado de tareas masivas de ofertas Yuju» con la etiqueta «Monitoreo externo» y el detalle de cambios (valor anterior → nuevo por SKU) en «Ver cambios detectados».
- Limitación: un importador que cambie solo `stock_available` por SQL directo sin tocar `product.date_upd` no deja marca de tiempo y no se detecta.

## 2026-10-19 — Sanitización y complementación de nombres para Address y Customer en webhooks de órdenes (v1.0.10)
- Diagnóstico de error en webhook 569 (`updated-order`): al procesar eventos `updated-order`, `updateOrderFromYuju()` creaba la orden invocando directamente `createOrderFromYujuLocked()` sin aplicar antes el mapeo configurable de campos (`YujuOrderFieldMapping::apply()`). Además, en `adaptYujuOrderData()` se requería que tanto `shipping.first_name` como `shipping.last_name` vinieran poblados simultáneamente para usar el nombre del destinatario, lo que causaba que ante nombres donde el marketplace (p. ej. TikTok Shop) envía solo el nombre en `first_name` (`F***ma L***n`) y `last_name` vacío, se adoptara el ID numérico de usuario del cliente (`7496174680280762769`), y en `getOrCreateAddress()` se preservaban los dígitos con regex que incluía `0-9`, fallando en la validación estricta de PrestaShop `Validate::isName()` con el error `La propiedad Address->firstname no es válida`.
- Sanitización estricta de nombres compatible con PrestaShop: eliminación de dígitos `0-9`, asteriscos de enmascaramiento `*` y símbolos prohibidos (`!<>,;?=+()@#"°{}_$%:\/\\\\^`) en `YujuOrderFieldMapping::sanitizeName()`, conservando únicamente letras Unicode, acentos, espacios, guiones y apóstrofes válidos.
- Complementación inteligente de nombres y apellidos: implementación de `YujuOrderFieldMapping::sanitizeAndComplementNames()`. Si `first_name` contiene un nombre compuesto (p. ej. `Fma Ln` o `Juan Carlos Perez`) y `last_name` está ausente o vacío, se divide automáticamente asignando el apellido al último término y el resto al nombre. Si alguno de los dos campos no puede ser validado (p. ej. solo contenía dígitos o símbolos), se sustituye por el valor por defecto configurado en la tabla de mapeo de campos (`shipping_address.first_name` -> `Cliente`, `shipping_address.last_name` -> `Yuju`, etc.).
- Normalización bidireccional y blindaje en `getOrCreateAddress()` y `getOrCreateCustomer()`: resolución de nombres y apellidos antes de verificar direcciones existentes en base de datos y antes de persistir objetos `Address` y `Customer`, asegurando con doble verificación que `Validate::isName()` sea siempre verdadero.
- Aplicación de mapeo de campos en actualización de órdenes: invocación garantizada de `YujuOrderFieldMapping::apply()` en `updateOrderFromYuju()`.
- Bump de versión a `1.0.10` (`yuju.php`, `config.xml`, `config/config.php`).
- Control de concurrencia y prevención de ejecuciones solapadas: implementación de bloqueo de archivo atómico no bloqueante (`flock` en `cache/cron.lock`) en `cron.php` para evitar que ejecuciones concurrentes cada 5 minutos dupliquen tareas, consuman cupos o colisionen en base de datos.
- Corrección de terminación prematura en sincronización de productos: sustitución de `exit(0)` por `return` en `sync_products.php` cuando el sistema está al día, permitiendo que la auditoría de ofertas (Tarea 2) y el reporte general (Tarea 3) se ejecuten con normalidad.
- Descarga y renovación de reportes en auditoría programada: corrección en `audit_offers.php` para validar la vigencia del reporte (<12h en disco) y solicitar un reporte fresco cuando el anterior ha caducado, eliminando el bloqueo que reutilizaba indefinidamente reportes obsoletos de días anteriores.
- Registro cruzado entre sincronización y auditoría: al descargar `products-offer-report` en `sync_products.php`, se actualizan los timestamps de reporte y la tabla `yuju_product_reports`, evitando que `audit_offers.php` duplique la solicitud hacia la API de Yuju en el mismo ciclo.
- Corrección de evaluación de días para reporte general programado (`products-gral-report`): valor por defecto a todos los días (1 al 7) si la configuración se encuentra vacía en base de datos o en el panel administrativo, evitando que `isAllowedWeekdayToday()` devuelva `false` de forma silenciosa.
- Descarte de tareas abandonadas (>2h): auto-expiración de tareas pendientes o en procesamiento con más de 2 horas en `YujuProductGralReport`, impidiendo que peticiones huérfanas bloqueen indefinidamente futuras solicitudes programadas.
- Seguridad en manejo de excepciones de `gral_report.php`: protección de `yuju_gral_log()` contra redeclaración y sustitución de `exit(1)` por retorno seguro cuando se invoca desde el cron principal.
- Bump de versión a `1.0.9` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-15 — Modales y botones compactos para filtros masivos de lista y Excel (v1.0.8)
- Reemplazo de bloques expandidos en el panel de filtros por botones compactos en la barra de herramientas: `Filtrar por lista` y `Subir Excel/CSV`.
- Nuevo modal unificado (`#yuju-bulk-filter-modal`) con pestañas para "Lista de SKUs o Nombres" (textarea amplio de 8 filas) y "Subir archivo Excel o CSV" (carga de archivo, demos descargables y feedback).
- Los botones abren directamente el modal en la pestaña correspondiente sin recargar la página.
- Contador dinámico reflejado tanto en el badge del modal como en el botón de la barra de filtros (`Filtrar por lista (N)`).
- Botón "Aplicar Filtro" en el pie del modal con sincronización automática con el flujo de filtros principal.
- Bump de versión a `1.0.8` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-15 — Filtros masivos por listado (textarea) y carga de archivos Excel/CSV con plantillas demo (v1.0.7)
- Nuevo filtro por listado de texto (textarea): permite pegar múltiples SKUs o nombres de productos (uno por línea) con contador dinámico en tiempo real y coincidencia precisa por referencia o nombre.
- Nuevo filtro por archivo Excel o CSV: subida directa y parseo de archivos `.xlsx`, `.xls`, `.csv` o `.txt` nativamente sin dependencias externas mediante `YujuExcelHelper` (ZipArchive + SimpleXML).
- Detección inteligente de columnas: identifica automáticamente cabeceras como `sku`, `ref`, `referencia`, `nombre`, `name`, `producto`, etc., o extrae las primeras columnas disponibles.
- Plantillas demo descargables: botones de descarga directa para plantillas de ejemplo en Excel (`.xlsx` nativo formateado) y CSV (`.csv` con BOM UTF-8) directamente desde el panel de filtros.
- Persistencia y optimización de consultas: almacenamiento temporal en caché de listas de filtros masivos (`_PS_CACHE_DIR_ . 'yuju_bulk_filter_<id>.json'`) que viajan de forma compacta en la URL (`bulk_filter_id`), garantizando soporte perfecto con paginación, selector de elementos por página y acciones masivas (sincronizar y validar lotes filtrados).
- Integración completa en el flujo del controlador: compatibilidad con `hasActiveProductStatusFilters`, `getFilteredProductIds`, `sendAllFiltered` y chips activos en la interfaz con botón para remover el filtro en un clic.
- Bump de versión a `1.0.7` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-15 — Corrección de imágenes de producto y estado de sincronización en modal Yuju (v1.0.6)
- Corrección de URL de imagen en tiendas alojadas en subdirectorios (`/shop/`): resolución precisa de `__PS_BASE_URI__` y deducción automática de ruta base en JavaScript para evitar rutas rotas `/img/p/...` en lugar de `/shop/img/p/...`.
- Escalera de recuperación de imágenes (fallback ladder): si la imagen original no se encuentra, se intentan automáticamente las variantes estándar de PrestaShop (`-large_default.jpg`, `-home_default.jpg`, etc.) antes de ocultarla.
- Consistencia estricta en el estado de sincronización del producto: si un producto cuenta con ID de Yuju, el estado muestra siempre «Sincronizando» (si hay proceso activo) o «Sincronizado» (con etiquetas de advertencia o error en última sync si aplica); nunca queda en «—». Si no tiene ID y no hay error, muestra «No enviado».
- Actualización dinámica de cabecera del modal: el endpoint AJAX de historial retorna `current_status` (`yuju_product_id`, `sync_status`, `last_error`) para reflejar cambios en tiempo real sin recargar la página.
- Carga garantizada de assets compartidos (`yuju_product_info_modal.js`) mediante `setMedia()` en `AdminYujuCategoryBulkController`, `AdminYujuProductStatusController` y la clase base `AdminYujuController`.
- Bump de versión a `1.0.6` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-15 — Optimización drástica de rendimiento en Acciones por categoría (AdminYujuCategoryBulk) (v1.0.5)
- Eliminación de subconsulta correlacionada N+1 en `getYpsJoinSql()`: reemplazada por tabla derivada pre-agrupada (`MAX(id)` por `prestashop_product_id`), reduciendo de decenas de miles de ejecuciones por petición a 1 sola resolución en memoria.
- Auto-reparación e indexación en base de datos (`YujuSchemaRepair` v2): adición automática de índices faltantes en `ps_yuju_product_status` (`idx_status_product_latest`, `idx_status_product_sync`, `idx_yuju_product`), `ps_yuju_category_mapping` (`idx_ycm_ps_cat_sync`), `ps_yuju_sync_queue` (`idx_queue_status_created`) y `ps_category` (`idx_category_active_id`), evitando full table scans en catálogos grandes.
- Implementación de caché de corta duración (60s) en `getCategoryOverviewRows()` (`_PS_CACHE_DIR_ . 'yuju_cat_overview_*.json'`) con invalidación inteligente inmediata al guardar mapeos o enviar lotes de productos.
- Optimización de `getYujuCategoryOptions()` con caché en memoria estática y en disco (1h), evitando lecturas repetidas de `yuju_allowed_values.json` y consultas redundantes.
- Diagnóstico automático en log de PHP para cargas de overview que superen 0.5s.
- Bump de versión a `1.0.5` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-14 — Solución definitiva a visualización de canal e ID de orden Yuju (v1.0.4)
- Creación de script independiente `views/js/admin_order_view.js` con detección multinivel: extracción directa del DOM (detecta entrega "Yuju", referencia de pedido, ID de pedido y deduce canal desde correo o valores del servidor), compatibilidad total con Symfony/Twig en PrestaShop 8 y 9.
- Implementación de `hookActionAdminControllerSetMedia` para inyección de assets en controladores Symfony de pedidos, asegurando la entrega del JavaScript en todas las variantes de rutas administrativas.
- Registro redundante en ganchos de órdenes: `actionAdminControllerSetMedia`, `displayBackOfficeHeader`, `displayAdminOrderMainBottom`, `displayAdminOrderSideBottom`, `displayAdminOrderSide`, `displayAdminOrder`, `displayAdminOrderTabOrder` y `displayAdminOrderTabContentOrder`.
- Auto-registro de ganchos en `YujuUpdateManager::performUpdate()` inmediatamente tras la extracción del ZIP y en `__construct()` de `yuju.php` para tiendas ya actualizadas.
- Consulta SQL directa y robusta a `ps_orders`, `ps_customer`, `ps_carrier` y `ps_order_carrier`, evitando fallos silenciosos por falta de contexto ORM en Symfony.
- Eliminación de bloqueos tempranos en `getOrderChannelMetadata()`: garantiza que órdenes con transportista Yuju o referencia válida siempre devuelvan metadatos y nunca `null`.
- Bump de versión a `1.0.4` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-14 — Visualización de canal e ID de orden Yuju en Información básica (v1.0.3)
- Visualización de "Nombre del canal" e "ID de la orden de Yuju" dentro de `#orderBasicInfo` en la vista de pedidos del back office (`/sell/orders/{id}/view`).
- Mecanismo redundante de inyección: gancho global `displayBackOfficeHeader` más `displayAdminOrderMainBottom`, `displayAdminOrderSideBottom` y `displayAdminOrder`, con registro automático de hooks en tiendas actualizadas vía panel.
- Búsqueda resiliente de metadatos: localización por ID o referencia PrestaShop, auto-reparación de `prestashop_order_id` en `yuju_order_mapping`, respaldo en `yuju_webhook_logs`, resolución vía API Yuju y mapeo de nombres amigables (Mercado Libre, Amazon, Liverpool, etc.).
- Reducción de throttles de consulta a 2 minutos en lugar de 24 horas para evitar bloqueos prolongados durante revisiones.
- Versión bump a `1.0.3` (`yuju.php`, `config.xml`, `config/config.php`).

## 2026-10-13 — Renombrado del módulo: prestashopyuju → yuju
- Identidad de módulo cambiada a `yuju` (carpeta + clase `Yuju` + `$this->name = 'yuju'`): el ZIP instalable ahora es `yuju/yuju.php` y PrestaShop lo instala como módulo `yuju`.
- Archivo principal `prestashopyuju.php` → `yuju.php`; dominios de traducción `Modules.Prestashopyuju.*` → `Modules.Yuju.*` (XLF renombrados a `ModulesYujuAdmin` / `ModulesYujuShop`).
- `config.xml`, `YUJU_MODULE_NAME`, rutas `_PS_MODULE_DIR_` y todas las referencias internas (controladores, cron, plantillas, webhook, mails, SQL, composer.json) apuntan a `yuju`.
- Monitor: el empaquetador genera la raíz `yuju/`, la descarga pasa a `yuju_module.zip` y la validación lee `yuju.php` en vez de `prestashopyuju.php`.
- Versión: 1.0.2 → 1.1.0.
- Nota: es un cambio de identidad — en tiendas existentes equivale a un módulo nuevo (`modules/yuju`); la línea anterior (`v1`/1.1.x) conserva `prestashopyuju`.

## 2026-10-13

### Telemetría (monitor Yuju)
- Se reintegra el puente de telemetría nativo en `main`: `classes/YujuMonitor.php` y su `require` en `yuju.php`.
- Envío best-effort al monitor: `api.request` en `YujuApiClient::makeRequest` (metadatos de la petición) y agregados `sync.product` / `sync.error` en `YujuProductManager` (`syncProductsFromYuju` / `syncProductsToYuju`).
- Vinculación autorizada en `AdminYujuConfigurationController`: `YujuMonitor::ensureConnected()` en `initContent()` y `YujuMonitor::attemptRegistration()` tras una prueba de conectividad correcta.
- `YujuMonitor.php` se carga también en contextos CLI/cron (`require` en `YujuApiClient` y `YujuProductManager`), así la telemetría funciona fuera del back office.
- Versión alineada a `1.0.2` (`yuju.php`, `config/config.php`, `config.xml`).

## 2026-09-24

### SQL
- Unificación del esquema en un solo `sql/install.sql` (sin scripts incrementales).
- `sql/uninstall.sql` actualizado (incluye `yuju_logs` y `yuju_configuration`).
- Eliminados: `add_*.sql`, `update_add_queue_system.sql`, `fix_order_mapping_claim.sql`, `relax_category_mapping_yuju_unique.sql`, `install_temp.sql`.
- El módulo (`ensureSyncHistoryTable` / auditoría / reportes) lee tablas desde `install.sql`.
