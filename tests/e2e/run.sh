#!/bin/sh
# End-to-end: the real module and callback files on PHP's web server, in a stand-in WHMCS, against a stand-in API.
# Usage: tests/e2e/run.sh /path/to/vendor/autoload.php   (composer require illuminate/database)
# With STEGOPAY_TEST_KEY and STEGOPAY_TEST_WEBHOOK_SECRET set, it runs against the real StegoPay test mode instead.
set -eu
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
W=$(mktemp -d); WP=; AP=; trap 'kill $WP $AP 2>/dev/null; rm -rf "$W"' EXIT
mkdir -p "$HERE/root"; rm -rf "$HERE/root"/*; cp -R "$HERE/whmcs/." "$HERE/root/"; mkdir -p "$HERE/root/modules"; cp -R "$REPO/modules/gateways" "$HERE/root/modules/"
export E2E_AUTOLOAD="$1" E2E_DB="$W/whmcs.sqlite" E2E_PARAMS="$W/params.json" E2E_API_STATE="$W/api.json"
export E2E_SYSTEMURL=http://127.0.0.1:8471 STEGOPAY_WHMCS_ALLOW_LOCAL_HTTP=1
if [ -n "${STEGOPAY_TEST_KEY:-}" ]; then
  REAL=1; KEY=$STEGOPAY_TEST_KEY; SECRET=$STEGOPAY_TEST_WEBHOOK_SECRET; API=https://api.stegopay.com
else
  REAL=; KEY=stego_test_e2e; SECRET=whsec_e2e_test; API=http://127.0.0.1:8472
fi
touch "$W/whmcs.sqlite"
printf '{"testMode":"on","testApiKey":"%s","testWebhookSecret":"%s","liveApiKey":"","liveWebhookSecret":"whsec_live_e2e","acceptLate":"on","apiBase":"%s"}' "$KEY" "$SECRET" "$API" > "$E2E_PARAMS"
php -r '
require getenv("E2E_AUTOLOAD"); $db=new Illuminate\Database\Capsule\Manager(); $db->addConnection(["driver"=>"sqlite","database"=>getenv("E2E_DB")]); $db->setAsGlobal();
$s=$db::schema();
$s->create("tblcurrencies",function($t){$t->increments("id");$t->string("code");$t->decimal("rate",10,5);});
$s->create("tblclients",function($t){$t->increments("id");$t->integer("currency");});
$s->create("tblinvoices",function($t){$t->increments("id");$t->integer("userid");$t->string("status");});
$s->create("tblaccounts",function($t){$t->increments("id");$t->integer("invoiceid");$t->string("transid");$t->decimal("amountin",10,2);$t->decimal("fees",10,2);$t->string("gateway");});
$s->create("tblcredit",function($t){$t->increments("id");$t->integer("clientid");$t->decimal("amount",10,2);$t->string("description");});
$s->create("tblgatewaylog",function($t){$t->increments("id");$t->string("gateway");$t->text("data");$t->string("result");});
$db::table("tblcurrencies")->insert([["code"=>"EUR","rate"=>"1.00000"],["code"=>"USD","rate"=>"1.08700"]]);
$db::table("tblclients")->insert([["currency"=>1]]);
$db::table("tblinvoices")->insert([["userid"=>1,"status"=>"Unpaid"]]);'
php -S 127.0.0.1:8471 -t "$HERE/root" >/dev/null 2>&1 & WP=$!
php -S 127.0.0.1:8472 "$HERE/fake_api.php" >/dev/null 2>&1 & AP=$!
sleep 1
fail() { echo "FAIL: $*"; exit 1; }
q() { php -r 'require getenv("E2E_AUTOLOAD"); $db=new Illuminate\Database\Capsule\Manager(); $db->addConnection(["driver"=>"sqlite","database"=>getenv("E2E_DB")]); $db->setAsGlobal(); echo json_encode($db::select($argv[1]));' "$1"; }

# 1. The invoice page's button (EUR 46.00 invoice #1)
FORM=$(php "$HERE/render_button.php" 1 46.00 EUR 2>"$W/err")
grep -q "Cryptocurrency" "$W/err" || fail "customer-facing name"
echo "$FORM" | php -r "echo strip_tags(stream_get_contents(STDIN));" | grep -qi stego && fail "button text mentions StegoPay"
ARGS=$(echo "$FORM" | php -r 'preg_match_all("/name=\"([^\"]+)\" value=\"([^\"]*)\"/", stream_get_contents(STDIN), $m, PREG_SET_ORDER); $o=[]; foreach($m as $x){$o[]="--data-urlencode ".escapeshellarg($x[1]."=".html_entity_decode($x[2],ENT_QUOTES));} echo implode(" ",$o);')
echo "ok   button rendered"

# 2. Customer clicks it: 303 to the checkout, USD 50.00 asked
LOC=$(eval curl -s -o /dev/null -w '%{http_code}\ %{redirect_url}' $ARGS "$E2E_SYSTEMURL/modules/gateways/callback/stegopay.php")
case "$LOC" in "303 "*/checkout/pay_*) ;; *) fail "pay redirect: $LOC";; esac
CHECKOUT=${LOC#303 }; PID=${CHECKOUT##*/}
api() { curl -s -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' "$@"; }
if [ -n "$REAL" ]; then PAY=$(api "$API/v1/payments/$PID"); else PAY=$(php -r 'echo json_encode(json_decode(file_get_contents(getenv("E2E_API_STATE")),true)["payments"][$argv[1]]);' "$PID"); fi
echo "$PAY" | php -r '$s=json_decode(stream_get_contents(STDIN),true); exit($s["amount_usd"]==="50.00" && $s["metadata"]["currency"]==="EUR" && $s["metadata"]["amount"]==="46.00" && $s["description"]==="Invoice #1" ? 0 : 1);' || fail "payment body: $PAY"
LOC2=$(eval curl -s -o /dev/null -w '%{redirect_url}' $ARGS "$E2E_SYSTEMURL/modules/gateways/callback/stegopay.php")
[ "$LOC2" = "$CHECKOUT" ] || fail "second click made a new payment: $LOC2"
echo "ok   pay button -> checkout (EUR 46.00 = USD 50.00), second click reuses it"

# 3. Tampered button
BAD=$(eval curl -s -o /dev/null -w '%{http_code}' $(echo "$ARGS" | sed 's/amount=46.00/amount=1.00/') "$E2E_SYSTEMURL/modules/gateways/callback/stegopay.php")
[ "$BAD" = "400" ] || fail "tampered amount got $BAD"
echo "ok   tampered amount refused"

# 4. Webhook before it is really paid: ignored
hook() { TS=$(date +%s); BODY="{\"event_id\":\"e$2\",\"type\":\"$1\",\"created_at\":\"x\",\"data\":{\"payment_id\":\"$PID\"}}"
  SIG=$(printf '%s' "$TS.$BODY" | openssl dgst -sha256 -hmac "${3:-$SECRET}" -r | cut -d' ' -f1)
  curl -s -w ' %{http_code}' -H "X-Stego-Timestamp: $TS" -H "X-Stego-Signature: $SIG" -H 'Content-Type: application/json' --data-binary "$BODY" "$E2E_SYSTEMURL/modules/gateways/callback/stegopay.php"; }
R=$(hook payment.paid 1); [ "$R" = "ignored 200" ] || fail "unpaid webhook: $R"
R=$(hook payment.paid 2 wrong-secret); [ "$R" = "bad signature 401" ] || fail "bad sig: $R"
echo "ok   forged and premature webhooks change nothing"

# 5. Paid: invoice marked paid once, in euros
if [ -n "$REAL" ]; then
  R=$(api -X POST -d '{}' "$API/v1/test/payments/$PID/pay"); echo "$R" | grep -q '"status":"paid"' || fail "test pay: $R"
  echo "     (StegoPay test mode paid it: $(echo "$R" | php -r '$p=json_decode(stream_get_contents(STDIN),true); echo $p["asset"]," ",$p["amount"];'))"
else
  curl -s "http://127.0.0.1:8472/__pay?id=$PID" >/dev/null
fi
R=$(hook payment.paid 3); [ "$R" = "ok 200" ] || fail "paid webhook: $R"
R=$(hook payment.paid 3); [ "$R" = "already recorded 200" ] || fail "retry: $R"
[ "$(q "select status from tblinvoices where id=1")" = '[{"status":"Paid"}]' ] || fail "invoice not paid"
A=$(q "select invoiceid, transid, amountin, gateway from tblaccounts"); echo "$A" | grep -q "\"transid\":\"$PID\",\"amountin\":46" || fail "accounts: $A"
[ "$(q "select count(*) n from tblaccounts")" = '[{"n":1}]' ] || fail "paid twice"
echo "ok   paid webhook: invoice #1 Paid, 46.00 EUR recorded once ($A)"

# 6. Button on a paid invoice: refused
R=$(eval curl -s -o /dev/null -w '%{http_code}' $ARGS "$E2E_SYSTEMURL/modules/gateways/callback/stegopay.php"); [ "$R" = "400" ] || fail "paid invoice got $R"
echo "ok   paid invoice gets no new checkout"
echo "gateway log: $(q "select result from tblgatewaylog")"
echo "e2e: all passed${REAL:+ (real StegoPay test mode)}"
