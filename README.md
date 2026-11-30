# Tikkedo para WooCommerce

Plugin de WooCommerce que emite la boleta o la factura electrónica de cada pedido ante SUNAT (Perú) con la [API de Tikkedo](https://docs.tikkedo.com), y la nota de crédito cuando el pedido se reembolsa.

- El cliente elige boleta o factura en el checkout, clásico o por bloques. Para la factura se pide el RUC, que se valida en el servidor con su dígito verificador, y la razón social.
- El comprobante se emite cuando el pedido pasa a "Completado" o a "Procesando", según los ajustes.
- El número, el estado y los enlaces al PDF y al XML quedan en el pedido. El cliente ve su comprobante y su PDF en "Mi cuenta" y, si está activado, Tikkedo se los envía por correo.
- Los webhooks de Tikkedo actualizan el estado del comprobante, por ejemplo cuando SUNAT acepta una boleta en el resumen diario.
- Si la emisión falla, queda una nota en el pedido y un botón para reintentar.

El plugin no está publicado en wordpress.org. Se instala desde su zip de distribución.

## Requisitos

- WordPress 6.4 o superior y WooCommerce 9.8 o superior.
- PHP 8.1 o superior, con `curl`, `json` y `mbstring`. Es el mínimo del [SDK de PHP de Tikkedo](https://github.com/Tikkedo/sdk-php-library), que el plugin usa para llamar a la API.
- Una cuenta de Tikkedo con su llave de API. Hoy solo está habilitado el sandbox (`tk_test_…`): con una llave `tk_live_…`, la API responde `403 PRODUCTION_NOT_ENABLED`.

## Instalación

1. Genere el zip con `composer build` (ver [Desarrollo](#desarrollo)) o use uno ya generado.
2. En WordPress, vaya a **Plugins › Añadir nuevo › Subir plugin**, elija `tikkedo.zip` y active el plugin.

El zip incluye el SDK de PHP en `vendor/`, así que no necesita Composer en el servidor.

## Configuración

En **WooCommerce › Ajustes › Tikkedo**:

| Ajuste | Descripción |
|---|---|
| Llave de API | `tk_test_…` o `tk_live_…`. Después de guardarla solo se muestran su prefijo y sus últimos 4 caracteres. Para conservarla, deje el campo vacío. |
| RUC emisor | Solo si su cuenta de Tikkedo tiene varias empresas. Sin este dato, la API responde `422 ISSUER_REQUIRED`. Se valida con su dígito verificador al guardar. |
| Emitir el comprobante | Al pasar el pedido a "Completado" (por defecto) o a "Procesando". |
| Series | Boletas (`B001`), facturas (`F001`) y sus notas de crédito (`BC01`, `FC01`). Use series propias para las notas: el correlativo es por serie. Al guardar se pasan a mayúsculas y se validan: 4 caracteres, que empiezan con `F` (facturas y sus notas) o `B` (boletas y sus notas). Una serie inválida no se guarda. |
| Correo al cliente | "Enviar el comprobante al correo del cliente", activado por defecto. Envía el correo de facturación del pedido en `customer.email`, y Tikkedo le manda el PDF y el XML al cliente. |
| Afectación de las líneas sin impuesto | Para las líneas en las que WooCommerce no calculó impuesto: gravado (el precio incluye IGV), exonerado o inafecto. |
| Secreto del webhook | `whsec_…`. Igual que la llave, no se vuelve a mostrar completo. |

La emisión se encola con Action Scheduler (incluido en WooCommerce), así que el cambio de estado del pedido no espera la respuesta de SUNAT.

## Checkout

El plugin agrega los mismos campos a los dos checkouts de WooCommerce:

| Campo | Cuándo |
|---|---|
| Comprobante | Siempre: boleta o factura. |
| DNI | Opcional, solo para boleta. Si se ingresa, debe tener 8 dígitos. |
| RUC | Obligatorio para factura: 11 dígitos, prefijo 10, 15, 16, 17 o 20 y dígito verificador correcto. |
| Razón social | Obligatoria para factura. |

- **Checkout clásico** (shortcode `[woocommerce_checkout]`): los campos van al final de los datos de facturación (filtro `woocommerce_checkout_fields`).
- **Checkout por bloques**: los campos se registran con la API de campos adicionales del checkout (`woocommerce_register_additional_checkout_field`), en la sección de información adicional del pedido. El RUC y la razón social solo se muestran y se exigen si se elige factura, y el DNI solo si se elige boleta. Estas reglas condicionales requieren WooCommerce 9.8 o superior.

En los dos casos, la validación se hace en el servidor (también en `POST /wp-json/wc/store/v1/checkout`) y los valores se guardan en las mismas metas del pedido (`_billing_tikkedo_doc_type`, `_billing_tikkedo_ruc`, `_billing_tikkedo_razon_social` y `_billing_tikkedo_dni`), así que la emisión es la misma. Con el checkout por bloques, WooCommerce guarda además sus propias metas `_wc_other/tikkedo/…` y las muestra en el pedido.

## Cómo se arma el comprobante

| Pedido | Comprobante |
|---|---|
| Productos, envío y cargos | Un ítem por línea, con `unitPrice` (precio unitario **con** IGV) = (total de la línea + su impuesto) / cantidad. |
| Línea con impuesto en WooCommerce | `taxCode: "10"` (gravado). |
| Línea sin impuesto | La afectación configurada en los ajustes. |
| Cupones | Ya están restados del total de cada línea; no se envían además como descuento. |
| Líneas de monto cero (por ejemplo, envío gratis) | No se envían. |
| Moneda | La del pedido: `PEN`, `USD` o `EUR`. Otra moneda deja un error en el pedido. |
| Factura | Cliente con RUC (`documentType: "6"`), razón social y la dirección de facturación. |
| Boleta con DNI | `documentType: "1"`. |
| Boleta sin DNI | `documentType: "0"` (sin documento) y el nombre de facturación. |
| Correo de facturación | `customer.email`, si la casilla "Enviar el comprobante al correo del cliente" está activada y el correo es válido. Un correo inválido se omite para no frenar la emisión. Las notas de crédito llevan el mismo correo que su comprobante. |

Con `customer.email`, Tikkedo envía el PDF y el XML firmado al cliente cuando SUNAT acepta la factura o la nota. Las boletas y sus notas se envían cuando SUNAT acepta el resumen diario que las incluye. Ver [Correo al cliente](https://docs.tikkedo.com/panel/correo-al-cliente/).

El DNI es opcional en la boleta. La documentación de la API no fija un monto a partir del cual sea obligatorio, así que el plugin no lo exige. Si su negocio debe pedirlo, por ejemplo por el monto de la venta, valídelo en su tienda.

El total del comprobante es el del pedido, al céntimo. Tikkedo parte cada importe con IGV en valor e IGV sin cambiarlo, así que el comprobante suma lo mismo que los ítems enviados, sea cual sea la tasa. Si WooCommerce redondea los impuestos en el subtotal, los céntimos de redondeo van al ítem de mayor importe.

### Idempotencia

Cada comprobante se envía con una `Idempotency-Key` que identifica la venta: `wc-<sitio>-<pedido>-<tipo>`, donde `<sitio>` es un hash corto de la URL de la tienda, para que dos tiendas con la misma cuenta no compartan llaves. Si un reintento repite la llamada, la API devuelve el comprobante original y no emite otro. Las notas de crédito usan `wc-<sitio>-<pedido>-07-<reembolso>`.

Si SUNAT rechaza el comprobante o queda inválido, **Reintentar** emite uno nuevo con la llave `…-r1`, `…-r2`, etc. (lo mismo con una nota de crédito rechazada). Antes de reintentar, corrija el dato que indica la nota del pedido.

La llave solo cambia cuando el comprobante anterior quedó guardado en el pedido y rechazado. Tras un timeout, un error de red o un error de la API (`4xx` o `5xx`), el reintento usa la misma llave: si el comprobante llegó a crearse, la API devuelve el original en lugar de emitir otro. Un `422` no deja registrada la llave, así que, después de corregir el dato o el ajuste, el mismo reintento emite el comprobante.

## Notas de crédito

Al reembolsar un pedido con comprobante vigente se emite una nota de crédito, según [Emitir una nota de crédito](https://docs.tikkedo.com/emitir/nota-de-credito/):

- **Reembolso total** (el monto es el total del pedido y no hubo reembolsos anteriores): motivo `01` (anulación de la operación), con los mismos ítems del comprobante.
- **Reembolso parcial**: motivo `07` (devolución por ítem), con las líneas reembolsadas. Si el reembolso no indica líneas (solo un monto), no se emite la nota: queda un aviso en el pedido para que indique los ítems o la emita desde el panel de Tikkedo.

Si el reembolso llega antes que el comprobante (por ejemplo, un pedido reembolsado antes de completarse), la nota se emite justo después del comprobante. Mientras tanto, el pedido muestra el aviso y el botón **Reintentar**.

La nota lleva el mismo cliente del comprobante que modifica.

## Webhook

1. Registre la URL `https://su-tienda.com/wp-json/tikkedo/v1/webhook` como endpoint en Tikkedo (ver [Configurar endpoints](https://docs.tikkedo.com/webhooks/configurar/)). La URL exacta aparece en los ajustes del plugin.
2. Copie el `secret` de la respuesta en **Secreto del webhook**.

El endpoint verifica la firma `X-Tikkedo-Signature` con el SDK, sobre el cuerpo crudo, y actualiza el estado del comprobante en su pedido (`document.accepted`, `document.rejected`, `document.voided`, etc.). Respuestas:

- `400` si la firma no es válida.
- `409` si ningún pedido tiene ese comprobante y el comprobante se creó hace menos de 10 minutos (según su fecha de creación en el evento o, si no la trae, la fecha del evento). Cubre el caso en que el webhook llega antes de que la tienda guarde la respuesta de la emisión: Tikkedo reintenta la entrega.
- `200` con `result: "ignored"` si ningún pedido tiene el comprobante y es más antiguo: es de otro sistema de la misma cuenta (por ejemplo, del panel), y así no queda como entrega fallida.
- `200` en los demás casos.

Los eventos pueden llegar repetidos o desordenados. Aplicar el mismo evento dos veces no cambia nada, un estado definitivo (`accepted`, `accepted_with_observations`, `rejected`, `invalid`, `voided`) no vuelve a uno intermedio, y un comprobante anulado (`voided`) no cambia más.

Tikkedo solo entrega webhooks a URL HTTPS públicas. En un entorno local, use un túnel HTTPS.

## Archivos del comprobante

La API entrega el PDF y el XML solo con la llave, así que el plugin los sirve desde WordPress (`wp-admin/admin-post.php?action=tikkedo_file`). Pueden descargarlos quienes gestionan pedidos y quien tiene la clave del pedido, la misma que usa WooCommerce en la página de pedido recibido, también para compras como invitado. El PDF se pide a la API en cada descarga.

## Limitaciones

- **Líneas gratuitas**: las líneas de monto cero se omiten. SUNAT trata los regalos como transferencia gratuita, que la API todavía no admite.
- **Cargos negativos** (descuentos cargados como un cargo con monto negativo): la API no admite montos negativos y el pedido queda con un error. Use cupones.
- **Reembolsos sin líneas**: no generan nota de crédito automática (ver [Notas de crédito](#notas-de-crédito)).
- **Anulación (comunicación de baja)**: no se pide desde WooCommerce. Use el panel o la API.
- **Datos del cliente**: el RUC, la razón social y el DNI se toman del checkout. Si cambian después de emitir, el comprobante no cambia.
- **Reinstalación**: si la base de datos de la tienda se reinicia y los ids de pedido se repiten, las llaves de idempotencia también se repiten. La API devuelve el comprobante anterior si el cuerpo es idéntico, o `409 IDEMPOTENCY_KEY_REUSED` si es distinto.

## Desinstalación

Al borrar el plugin desde **Plugins**, `uninstall.php` elimina todas sus opciones, incluidas la llave de API y el secreto del webhook. Los comprobantes guardados en los pedidos se conservan, porque son registros tributarios de la tienda.

## Desarrollo

El SDK de PHP aún no está en Packagist. `composer.json` lo toma de un repositorio `path` (`../sdk-php-library`, con `symlink: false`), así que clone ambos repositorios uno al lado del otro:

```bash
git clone https://github.com/Tikkedo/sdk-php-library.git
git clone <este repositorio> woocommerce-php-plugin
cd woocommerce-php-plugin
composer install
composer test        # PHPUnit: payload desde un pedido simulado, RUC, checkouts clásico y por bloques, y webhook. Sin WordPress.
composer build       # dist/tikkedo.zip con el SDK dentro de vendor/
```

Cuando el SDK esté en Packagist, basta con quitar el bloque `repositories` y requerir `tikkedo/tikkedo-php` con su versión.

La URL de la API se cambia con la constante `TIKKEDO_BASE_URL` en `wp-config.php`, por ejemplo para probar contra una API local.

### Prueba e2e con Docker

`e2e/run.sh` levanta WordPress, WooCommerce y MySQL con Docker Compose, instala el plugin desde `dist/`, crea pedidos y emite contra la API indicada:

```bash
TIKKEDO_API_KEY="$(cat ruta/a/la/llave)" TIKKEDO_ISSUER_RUC=20000000001 e2e/run.sh
docker compose -f e2e/docker-compose.yml down -v
```

Cubre una factura con cupón y envío, una boleta sin DNI, una factura hecha con el checkout por bloques por la Store API (y el rechazo de un RUC con dígito verificador incorrecto), un error de validación con su reintento, un webhook firmado (válido e inválido), la descarga del PDF, las notas de crédito total y parcial, y los casos de la auditoría: reembolso antes que el comprobante, reintento tras un error de red (misma llave), reemisión de una boleta y de una nota rechazadas (`-r1`), webhooks desordenados y de un comprobante desconocido (`409` si es reciente), validación de series y RUC al guardar los ajustes y `uninstall.php`. Con `TIKKEDO_PG_CONTAINER=<contenedor de Postgres de la API local>`, revisa además que cada comprobante tenga el correo de facturación en `customer_email`, porque `GET /v1/documents/{id}` no lo devuelve. La llave se pasa por variable de entorno y no se escribe en archivos.

## Licencia

MIT. Ver [LICENSE](LICENSE).
