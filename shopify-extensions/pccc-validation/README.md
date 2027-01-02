# Shopify PCCC Checkout Validation (GPT 44c7219 #1/#2/#6)

Server-side enforcement theme JS cannot provide. NOT live until deployed
with Shopify CLI into a custom app and activated in Shopify admin
(Settings > Checkout > Checkout Rules / validation). Do not claim
Express/direct-checkout is server-enforced before then + bypass tests.

Rule (rewritten 44c7219, fail-closed GPT P2-8/P1-5): at
CHECKOUT_COMPLETION only, if any delivery group shipping country is KR, Shopify's native localized field
SHIPPING_CREDENTIAL_KR (checkout "Additional information" PCCC field)
must match P+12 digits, or a passport number (6-20 alphanumerics
with a digit) for foreign nationals without a PCCC -- Shopify help
says they enter their passport in this field, and a PCCC-only rule
blocked them (GPT 3dbd1f7 P1-2). Cart attributes (ship_country/PCCC_provided)
are buyer-forgeable via the Cart API and are NOT read or trusted --
the previous attribute-based rule was bypassable and is removed.
Earlier steps are not blocked (buyer has not reached the field yet).
Fail-closed destination: at CHECKOUT_COMPLETION, missing/empty
deliveryGroups, a group without deliveryAddress/countryCode, or a
malformed countryCode BLOCKS checkout (error target $.cart) -- unknown
destination is never treated as non-KR, even with a valid PCCC. Only
delivery groups that are ALL explicitly non-KR pass without a PCCC.
Validation functions run server-side incl. express checkout ONLY when
deployed+activated -- see "NOT resolved" below; that is not today.
Error target: $.cart.localizedField.SHIPPING_CREDENTIAL_KR (singular;
plural form silently drops the message per Shopify support 2026-07-30).
Format only; customs identity (name/phone/postcode match) unverified.
Entry point: src/index.js re-exports run from src/run.js (Shopify
CLI auto-build requires src/index.js/.ts; GPT 3dbd1f7 P1-1). Canonical
template aliases src/cart_validations_generate_run.js/.graphql point
at the same single implementation. Build deps (GPT b5634805 P1-2):
package.json (@shopify/shopify_function ~2.0.0 + graphql-codegen
config), package-lock.json (lockfile IS in-repo; `npm ci` installs
from it) and schema.graphql are in-repo. Local build verified
2027-01-01 with @shopify/cli 5.2.10 in a scratch app
(`shopify app function build --path extensions/pccc-validation`
-> "Function built successfully") and again 2027-01-02
(function.wasm 2890 bytes). Local build success is NOT deployment
and NOT activation: dist/function.wasm is NOT in-repo, nothing was
`shopify app deploy`-ed, and the current Basic plan cannot enable a
custom-app Function at all (Plus-only), so deploy/activation is
plan-blocked, not merely pending. Live empty-PCCC gate today
(visitor-tested 2027-01-02) is the third-party BoomGate Checkout
Validation free plan: 1 rule, blocks checkout when shipping
country=KR and native SHIPPING_CREDENTIAL_KR is empty, Korean error
on the field; empty blocked / P+12 clears / re-empty blocks again,
no payment/order. BoomGate checks emptiness only, not P+12/passport
format -- this Function's format check is still not live. Tonggwan
remains the post-order hold.

Storage (#3): the native field value lands on the Shopify order
(order details page, per Shopify help "Shipping to South Korea") in
plaintext inside Shopify -- that is platform-native storage, not
encrypted by us. Controls: restrict staff/API scopes that can read
orders, use it only for the shipping label/customs, never copy it to
notes/attributes/logs. Cart/theme never store the full number.
OPEN TODO (not solved): there is NO implemented retention/deletion
mechanism for the native plaintext value -- no scheduled redaction,
no verified Shopify privacy-tool (customer data erasure / order
redaction) procedure tested on a real order, no owner or retention
period decided. Until that procedure exists and is tested, do not
claim the number is deleted after delivery/dispute window.

NOT resolved (do not claim otherwise):
- This Function is NOT deployed and NOT enabled: current Basic plan
  cannot enable a custom-app Function (Plus limitation). Its format
  check AND its fail-closed unknown-country check are code+tests only.
- Live gate is BoomGate free plan, 1 rule, EMPTY-VALUE ONLY: a
  wrong-format non-empty value (e.g. "123") passes BoomGate today.
  BoomGate's behaviour for missing/unknown shipping country is
  unverified -- do not assume it fail-closes like run.js.
- Express paths (PayPal Express, Shop Pay, Apple/Google Pay, direct
  /checkout) are NOT fully covered: no server-side format enforcement
  exists on them today, and bypass tests per DEPLOY.md B4 have not
  been run against an activated Function (there is none). Theme JS
  cannot intercept express iframes reliably either.
- Native-field plaintext retention/deletion: open TODO above.

Deploy (owner/Shopify CLI, needs app + store auth; plan-blocked on
Basic -- Plus/custom-distribution prerequisite, see DEPLOY.md):
  shopify app generate extension --template cart_checkout_validation
  copy src/ (incl. index.js) + shopify.extension.toml (api_version 2026-01),
  shopify app deploy, activate validation with blockOnFailure=true,
  then bypass-test: forged cart attributes, direct /checkout,
  PayPal Express, Shop Pay, KR valid/invalid/empty PCCC, KR passport, non-KR.
Local logic test: node shopify-extensions/pccc-validation/test/run.test.mjs

Deployment package / step-by-step (CLI vs browser, completion criteria,
WP PCCC email-token log-redaction acceptance checklist):
see DEPLOY.md in this directory. Status 2027-01-02: logic tests 30/30
PASS locally, package-lock.json in-repo, local build verified
(wasm not in-repo); NOT deployed, NOT activated, Basic cannot enable
custom Function; live empty-value gate = BoomGate free plan (1 rule).
