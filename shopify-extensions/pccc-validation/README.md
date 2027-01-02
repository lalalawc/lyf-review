# Shopify PCCC Checkout Validation (GPT 44c7219 #1/#2/#6)

Server-side enforcement theme JS cannot provide. NOT live until deployed
with Shopify CLI into a custom app and activated in Shopify admin
(Settings > Checkout > Checkout Rules / validation). Do not claim
Express/direct-checkout is server-enforced before then + bypass tests.

Rule (rewritten 44c7219): at CHECKOUT_COMPLETION only, if any delivery
group shipping country is KR, Shopify's native localized field
SHIPPING_CREDENTIAL_KR (checkout "Additional information" PCCC field)
must match P+12 digits, or a passport number (6-20 alphanumerics
with a digit) for foreign nationals without a PCCC -- Shopify help
says they enter their passport in this field, and a PCCC-only rule
blocked them (GPT 3dbd1f7 P1-2). Cart attributes (ship_country/PCCC_provided)
are buyer-forgeable via the Cart API and are NOT read or trusted --
the previous attribute-based rule was bypassable and is removed.
Earlier steps are not blocked (buyer has not reached the field yet).
Validation functions run server-side incl. express checkout.
Error target: $.cart.localizedField.SHIPPING_CREDENTIAL_KR (singular;
plural form silently drops the message per Shopify support 2026-07-30).
Format only; customs identity (name/phone/postcode match) unverified.
Entry point: src/index.js re-exports run from src/run.js (Shopify
CLI auto-build requires src/index.js/.ts; GPT 3dbd1f7 P1-1). Canonical
template aliases src/cart_validations_generate_run.js/.graphql point
at the same single implementation. Build deps (GPT b5634805 P1-2):
package.json (@shopify/shopify_function ~2.0.0 + graphql-codegen
config) and schema.graphql are now in-repo. Verified 2027-01-01 with
@shopify/cli 5.2.10 in a scratch app: `npm install` in this directory,
then `shopify app function build --path extensions/pccc-validation`
-> "Function built successfully", dist/function.wasm generated.
Deploy/activation still needs the real app + store auth
(shopify app deploy + admin activation, blockOnFailure=true).

Storage (#3): the native field value lands on the Shopify order
(order details page, per Shopify help "Shipping to South Korea") in
plaintext inside Shopify -- that is platform-native storage, not
encrypted by us. Controls: restrict staff/API scopes that can read
orders, use it only for the shipping label/customs, never copy it to
notes/attributes/logs, review retention (delete/redact per Shopify
privacy tools after delivery + dispute window). Cart/theme never
store the full number.

Deploy (owner/Shopify CLI, needs app + store auth):
  shopify app generate extension --template cart_checkout_validation
  copy src/ (incl. index.js) + shopify.extension.toml (api_version 2026-01),
  shopify app deploy, activate validation with blockOnFailure=true,
  then bypass-test: forged cart attributes, direct /checkout,
  PayPal Express, Shop Pay, KR valid/invalid/empty PCCC, KR passport, non-KR.
Local logic test: node shopify-extensions/pccc-validation/test/run.test.mjs

Deployment package / step-by-step (CLI vs browser, completion criteria):
see DEPLOY.md in this directory. Status 2027-01-02: logic tests 14/14
PASS locally; NOT deployed, NOT activated.
