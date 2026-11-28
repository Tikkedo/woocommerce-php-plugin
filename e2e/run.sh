#!/usr/bin/env sh
# Prueba e2e contra una API de Tikkedo (por defecto, la local en http://host.docker.internal:8090).
# Uso: TIKKEDO_API_KEY="$(cat ruta/a/la/llave)" [TIKKEDO_ISSUER_RUC=20…] e2e/run.sh
# Deja los contenedores arriba para inspeccionarlos; para borrarlos: docker compose -f e2e/docker-compose.yml down -v
set -eu
cd "$(dirname "$0")"
: "${TIKKEDO_API_KEY:?Defina TIKKEDO_API_KEY con una llave tk_test_}"
TIKKEDO_BASE_URL="${TIKKEDO_BASE_URL:-http://host.docker.internal:8090}"
TIKKEDO_WEBHOOK_SECRET="whsec_e2e_$(openssl rand -hex 12)"
TIKKEDO_ISSUER_RUC="${TIKKEDO_ISSUER_RUC:-}"
export TIKKEDO_API_KEY TIKKEDO_WEBHOOK_SECRET TIKKEDO_ISSUER_RUC
SITE=http://localhost:8098

wp() { docker compose run --rm -T -e TIKKEDO_API_KEY -e TIKKEDO_WEBHOOK_SECRET -e TIKKEDO_ISSUER_RUC cli "$@"; }
step() { printf '\n== %s\n' "$1"; }

step "Zip de distribución"
../bin/build-zip.sh >/dev/null

step "WordPress + WooCommerce"
docker compose up -d --wait db wordpress
until wp config path >/dev/null 2>&1; do sleep 2; done
wp core is-installed 2>/dev/null || wp core install --url="$SITE" --title=Tienda --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp plugin is-installed woocommerce || wp plugin install woocommerce
wp plugin activate woocommerce tikkedo
wp config set TIKKEDO_BASE_URL "$TIKKEDO_BASE_URL"
wp eval-file /scenario.php setup

step "Pedidos (factura con cupón, boleta sin DNI, factura con RUC inválido)"
wp eval-file /scenario.php orders
wp action-scheduler run --hooks=tikkedo_emit_order,tikkedo_emit_credit_note --force
wp eval-file /scenario.php show

step "Reintento del pedido con error"
wp eval-file /scenario.php retry

step "Webhook: firma válida e inválida"
STATE="$(wp eval-file /scenario.php show)"
BOLETA_DOC="$(printf '%s' "$STATE" | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s[1]["docs"][0]["id"];')"
event() { # event <documentId> <status> [created]: entrega firmada como la del worker de webhooks de Tikkedo.
  CREATED="${3:-$(date -u +%Y-%m-%dT%H:%M:%SZ)}"
  BODY="{\"id\":\"evt_$(openssl rand -hex 4)\",\"type\":\"document.$2\",\"created\":\"$CREATED\",\"data\":{\"documentId\":\"$1\",\"status\":\"$2\",\"sunat\":{\"code\":null,\"message\":\"(simulado)\"}}}"
  T="$(date +%s)"
  SIG="t=$T,v1=$(printf '%s' "$T.$BODY" | openssl dgst -sha256 -hmac "$TIKKEDO_WEBHOOK_SECRET" -r | cut -d' ' -f1)"
  curl -s -w ' %{http_code}\n' -H 'Content-Type: application/json' -H "X-Tikkedo-Signature: $SIG" --data-raw "$BODY" "$SITE/?rest_route=/tikkedo/v1/webhook"
}
echo "firma válida: $(event "$BOLETA_DOC" accepted)"
curl -s -o /dev/null -w 'firma inválida: %{http_code}\n' -H 'Content-Type: application/json' -H "X-Tikkedo-Signature: t=$(date +%s),v1=00" --data-raw '{"id":"evt_x","type":"document.accepted","data":{}}' "$SITE/?rest_route=/tikkedo/v1/webhook"

step "PDF desde la página del pedido (clave del pedido)"
FACTURA_URL="$(printf '%s' "$STATE" | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo "order=".$s[0]["order"]."&doc=".$s[0]["docs"][0]["id"]."&key=".$s[0]["key"];')"
# El comprobante puede seguir en pending unos segundos: el PDF existe cuando se firma.
for _ in 1 2 3 4 5 6 7 8 9 10; do
  MAGIC="$(curl -s "$SITE/wp-admin/admin-post.php?action=tikkedo_file&file=pdf&$FACTURA_URL" | head -c 4)"
  [ "$MAGIC" = "%PDF" ] && break
  sleep 3
done
echo "PDF: $MAGIC"
curl -s -o /dev/null -w 'sin clave: %{http_code}\n' "$SITE/wp-admin/admin-post.php?action=tikkedo_file&file=pdf&$(printf '%s' "$FACTURA_URL" | sed 's/&key=.*//')"

wp eval 'foreach (get_option("tikkedo_e2e_orders") as $id) { echo $id, " ", wp_json_encode(array_column(Tikkedo_Emitter::docs(wc_get_order($id)), "status", "number")), "\n"; }'

step "Checkout por bloques (Store API) con los campos adicionales"
J="$(mktemp)"
COURSE_ID="$(wp eval 'echo wc_get_product_id_by_sku("CURSO-1");')"
NONCE="$(curl -s -c "$J" -b "$J" -D - -o /dev/null "$SITE/?rest_route=/wc/store/v1/cart" | tr -d '\r' | awk 'tolower($1)=="nonce:" {print $2}')"
store() { curl -s -c "$J" -b "$J" -H "Nonce: $NONCE" -H 'Content-Type: application/json' --data-raw "$2" "$SITE/?rest_route=/wc/store/v1/$1"; }
store cart/add-item "{\"id\":$COURSE_ID,\"quantity\":1}" >/dev/null
CHECKOUT='{"billing_address":{"first_name":"Luis","last_name":"Rojas","address_1":"Av. Brasil 456","city":"Lima","state":"LIM","postcode":"15001","country":"PE","email":"luis@example.com"},"payment_method":"cod","additional_fields":{"tikkedo/doc_type":"01","tikkedo/ruc":"RUC_AQUI","tikkedo/razon_social":"Comercial Andina SAC"}}'
echo "RUC con dígito verificador incorrecto: $(store checkout "$(printf '%s' "$CHECKOUT" | sed 's/RUC_AQUI/20131312954/')" | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo $r["data"]["status"] ?? "", " ", $r["message"] ?? "";')"
BLOCKS_ORDER="$(store checkout "$(printf '%s' "$CHECKOUT" | sed 's/RUC_AQUI/20131312955/')" | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo $r["order_id"] ?? ("ERROR " . json_encode($r));')"
echo "Pedido por bloques: $BLOCKS_ORDER"
rm -f "$J"
wp eval-file /scenario.php blocks_order "$BLOCKS_ORDER"
wp action-scheduler run --hooks=tikkedo_emit_order --force

step "Reembolsos: total de la factura (motivo 01) y parcial de la boleta (motivo 07)"
wp eval-file /scenario.php refunds
wp action-scheduler run --hooks=tikkedo_emit_order,tikkedo_emit_credit_note --force
FINAL="$(wp eval-file /scenario.php show)"
printf '%s\n' "$FINAL"

step "Auditoría 1: reembolso antes que el comprobante"
wp eval-file /scenario.php audit_setup
wp action-scheduler run --hooks=tikkedo_emit_order,tikkedo_emit_credit_note --force >/dev/null
wp eval-file /scenario.php audit_show
wp eval-file /scenario.php audit_complete
wp action-scheduler run --hooks=tikkedo_emit_order,tikkedo_emit_credit_note --force >/dev/null
AUDIT="$(wp eval-file /scenario.php audit_show)"
printf '%s\n' "$AUDIT"
doc_id() { printf '%s' "$AUDIT" | php -r '$s=json_decode(stream_get_contents(STDIN),true); foreach($s["docs"] as $d) if($d["type"]===$argv[1]) $id=$d["id"]; echo $id;' "$1"; }

step "Auditoría 2: boleta rechazada, reintento con error de red y reintento correcto"
echo "rechazo simulado: $(event "$(doc_id 03)" rejected)"
wp config set TIKKEDO_BASE_URL "http://host.docker.internal:9" >/dev/null
wp eval-file /scenario.php audit_retry
echo "tras el error de red: $(wp eval-file /scenario.php audit_show | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo count($s["docs"]), " comprobantes; error: ", $s["error"];')"
wp config set TIKKEDO_BASE_URL "$TIKKEDO_BASE_URL" >/dev/null
wp eval-file /scenario.php audit_retry
AUDIT="$(wp eval-file /scenario.php audit_show)"
printf '%s\n' "$AUDIT"

step "Auditoría 3: nota de crédito rechazada y reemitida"
echo "rechazo simulado: $(event "$(doc_id 07)" rejected)"
wp eval-file /scenario.php audit_retry
AUDIT="$(wp eval-file /scenario.php audit_show)"
printf '%s\n' "$AUDIT"

step "Auditoría 4: webhooks desordenados y comprobante desconocido"
echo "accepted: $(event "$(doc_id 03)" accepted)"
echo "needs_review después de accepted: $(event "$(doc_id 03)" needs_review)"
echo "voided: $(event "$(doc_id 03)" voided)"
echo "accepted después de voided: $(event "$(doc_id 03)" accepted)"
echo "comprobante desconocido y reciente: $(event "00000000-0000-4000-8000-000000000000" accepted)"
echo "comprobante desconocido y antiguo: $(event "00000000-0000-4000-8000-000000000000" accepted 2026-01-01T00:00:00Z)"
wp eval-file /scenario.php audit_show | grep '"status"'

step "Auditoría 5: validación de la serie y del RUC emisor al guardar los ajustes"
JAR="$(mktemp)"
curl -s -c "$JAR" -b "$JAR" -o /dev/null "$SITE/wp-login.php"
curl -s -c "$JAR" -b "$JAR" -o /dev/null -d "log=admin&pwd=admin&wp-submit=Log+In&testcookie=1" "$SITE/wp-login.php"
FORM="$(curl -s -b "$JAR" "$SITE/wp-admin/admin.php?page=wc-settings&tab=tikkedo")"
WPNONCE="$(printf '%s' "$FORM" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')"
SAVED="$(curl -s -b "$JAR" --data-urlencode "_wpnonce=$WPNONCE" -d "save=1&tikkedo_api_key=&tikkedo_webhook_secret=&tikkedo_issuer_ruc=20131312954&tikkedo_emit_on=completed&tikkedo_send_email=1&tikkedo_series_boleta=b002&tikkedo_series_factura=B001&tikkedo_series_nc_boleta=BC01&tikkedo_series_nc_factura=FC1&tikkedo_default_tax_code=10" "$SITE/wp-admin/admin.php?page=wc-settings&tab=tikkedo")"
printf '%s' "$SAVED" | grep -o 'La serie &quot;[A-Z0-9]*&quot; no es válida\|El RUC emisor &quot;[0-9]*&quot; no es válido' | sed 's/&quot;/"/g' | sort -u
rm -f "$JAR"
wp eval 'foreach (array("tikkedo_issuer_ruc","tikkedo_series_boleta","tikkedo_series_factura","tikkedo_series_nc_factura") as $o) echo $o, "=", get_option($o), "\n";'

# GET /v1/documents/:id no devuelve customer.email: con una base local de Tikkedo se revisa la columna customer_email.
# Uso: TIKKEDO_PG_CONTAINER=<contenedor de Postgres de la API local> e2e/run.sh
if [ -n "${TIKKEDO_PG_CONTAINER:-}" ]; then
  step "Correo del cliente en los comprobantes (customer_email)"
  IDS="$(printf '%s' "$FINAL" | php -r '$s=json_decode(stream_get_contents(STDIN),true); $ids=[]; foreach($s as $o) foreach($o["docs"] as $d) $ids[]="\x27".$d["id"]."\x27"; echo implode(",", $ids);')"
  printf 'select id, coalesce(customer_email, %s) from documents where id in (%s);\n' "'(sin correo)'" "$IDS" \
    | docker exec -i "$TIKKEDO_PG_CONTAINER" sh -c 'psql -U "$POSTGRES_USER" -d "${POSTGRES_DB:-$POSTGRES_USER}" -At'
fi

step "Auditoría 6: uninstall.php borra las opciones del plugin"
wp eval 'echo "antes: ", count(array_filter(Tikkedo_Settings::OPTIONS, static fn($o) => false !== get_option($o))), " opciones\n";'
wp plugin deactivate tikkedo >/dev/null
wp plugin uninstall tikkedo --skip-delete
wp eval 'foreach (array("tikkedo_api_key","tikkedo_webhook_secret","tikkedo_issuer_ruc","tikkedo_emit_on","tikkedo_send_email","tikkedo_series_boleta","tikkedo_series_factura","tikkedo_series_nc_boleta","tikkedo_series_nc_factura","tikkedo_default_tax_code") as $o) if (false !== get_option($o)) echo "QUEDA ", $o, "\n"; echo "después: revisado\n";'
