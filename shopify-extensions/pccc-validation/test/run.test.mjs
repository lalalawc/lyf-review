import { run } from "../src/run.js";
let fail = 0;
const check = (name, got, want) => {
  const ok = got === want; if (!ok) fail++;
  console.log(`${ok ? "PASS" : "FAIL"} ${name}: got ${got} want ${want}`);
};
const blocked = (input) => run(input).operations.length > 0;
const kr = { deliveryGroups: [{ deliveryAddress: { countryCode: "KR" } }] };
const done = { buyerJourney: { step: "CHECKOUT_COMPLETION" } };
// Forged cart attributes must NOT pass (GPT 44c7219 #1 regression).
check("forged attributes blocked", blocked({ ...done, cart: { ...kr,
  shipCountry: { value: "KR" }, pcccProvided: { value: "yes" } } }), true);
check("KR no PCCC blocked", blocked({ ...done, cart: { ...kr } }), true);
check("KR bad format blocked", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "123" }] } }), true);
check("KR valid PCCC passes", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "P123456789012" }] } }), false);
check("KR lowercase pccc passes", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: " p123456789012 " }] } }), false);
check("non-KR passes", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "US" } }] } }), false);
check("cart step not blocked", blocked({ buyerJourney: { step: "CART_INTERACTION" },
  cart: { ...kr } }), false);
check("checkout interaction not blocked", blocked({
  buyerJourney: { step: "CHECKOUT_INTERACTION" }, cart: { ...kr } }), false);
// Passport numbers (GPT 3dbd1f7 P1-2): foreign buyers without a PCCC
// enter their passport in the native field; must not be blocked.
check("KR passport passes", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "M12345678" }] } }), false);
check("KR numeric-only passport passes (6791bc P2-1)", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "123456789" }] } }), false);
check("KR short junk blocked", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "ABC12" }] } }), true);
check("KR letters-only blocked", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "ABCDEFGH" }] } }), true);
check("KR empty blocked", blocked({ ...done, cart: { ...kr,
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "  " }] } }), true);
const err = run({ ...done, cart: { ...kr } }).operations[0].validationAdd.errors[0];
check("error target singular localizedField", err.target,
  "$.cart.localizedField.SHIPPING_CREDENTIAL_KR");
// Fail-closed destination (GPT P2-8/P1-5): unknown country at
// CHECKOUT_COMPLETION blocks; only explicit non-KR passes w/o PCCC.
check("missing deliveryGroups blocked", blocked({ ...done, cart: {} }), true);
check("empty deliveryGroups blocked", blocked({ ...done, cart: {
  deliveryGroups: [] } }), true);
check("null deliveryGroups blocked", blocked({ ...done, cart: {
  deliveryGroups: null } }), true);
check("group without address blocked", blocked({ ...done, cart: {
  deliveryGroups: [{}] } }), true);
check("group null blocked", blocked({ ...done, cart: {
  deliveryGroups: [null] } }), true);
check("empty countryCode blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "" } }] } }), true);
check("malformed countryCode blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "KOR" } }] } }), true);
check("non-string countryCode blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: 82 } }] } }), true);
check("unknown country blocked even with valid PCCC", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: {} }],
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "P123456789012" }] } }), true);
check("KR+unknown mixed blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "KR" } },
                   { deliveryAddress: {} }],
  localizedFields: [{ key: "SHIPPING_CREDENTIAL_KR", value: "P123456789012" }] } }), true);
check("US+unknown mixed blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "US" } },
                   { deliveryAddress: { countryCode: null } }] } }), true);
check("KR+US no PCCC blocked", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "KR" } },
                   { deliveryAddress: { countryCode: "US" } }] } }), true);
check("lowercase kr still KR (blocked w/o PCCC)", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: " kr " } }] } }), true);
check("explicit non-KR multi-group passes", blocked({ ...done, cart: {
  deliveryGroups: [{ deliveryAddress: { countryCode: "US" } },
                   { deliveryAddress: { countryCode: "JP" } }] } }), false);
check("unknown country not blocked before completion", blocked({
  buyerJourney: { step: "CHECKOUT_INTERACTION" }, cart: {} }), false);
const unknownErr = run({ ...done, cart: {} }).operations[0].validationAdd.errors[0];
check("unknown-country error target is $.cart", unknownErr.target, "$.cart");
process.exit(fail ? 1 : 0);
