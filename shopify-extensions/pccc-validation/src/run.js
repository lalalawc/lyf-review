// @ts-check
/**
 * Cart/checkout validation (GPT 44c7219 #1/#2): KR shipping requires a
 * format-valid PCCC in Shopify's NATIVE localized field
 * (SHIPPING_CREDENTIAL_KR, the checkout "Additional information" PCCC
 * field). Cart attributes are buyer-forgeable via the Cart API and are
 * NEVER trusted here -- ship_country/PCCC_provided are not even read.
 * Enforced only at CHECKOUT_COMPLETION: earlier steps (cart, address
 * entry) legitimately have no PCCC yet, blocking them would lock the
 * buyer out of the very field they must fill. Validation functions run
 * server-side incl. express checkout (Shop Pay/PayPal/Apple/Google Pay).
 * Format only: PCCC P+12 digits, or passport number (foreign buyers
 * without a PCCC enter their passport in this field per Shopify help;
 * GPT 3dbd1f7 P1-2 -- a PCCC-only regex blocked them outright).
 * Passport format is country-varying and shipping country is not the
 * issuing country, so accept the unified rule (GPT 6791bc P2-1,
 * identical both stores): 6-20 alphanumerics with at least one digit
 * (pure-numeric US/GB/RU passports are legal). Format only.
 * @param {{buyerJourney?:{step?:string},cart:{localizedFields?:Array<{key?:string,value?:string}>,
 *   deliveryGroups?:Array<{deliveryAddress?:{countryCode?:string}}>}}} input
 */
export function run(input) {
  const step = input && input.buyerJourney && input.buyerJourney.step;
  if (step !== "CHECKOUT_COMPLETION") return { operations: [] };
  const cart = (input && input.cart) || {};
  const groups = Array.isArray(cart.deliveryGroups) ? cart.deliveryGroups : [];
  const shipsToKR = groups.some(
    (g) => g && g.deliveryAddress && g.deliveryAddress.countryCode === "KR"
  );
  if (!shipsToKR) return { operations: [] };
  const fields = Array.isArray(cart.localizedFields) ? cart.localizedFields : [];
  const pccc = fields.find((f) => f && f.key === "SHIPPING_CREDENTIAL_KR");
  const value = pccc && typeof pccc.value === "string"
    ? pccc.value.trim().toUpperCase() : "";
  if (/^P[0-9]{12}$/.test(value)) return { operations: [] };
  if (/^[A-Z0-9]{6,20}$/.test(value) && /[0-9]/.test(value))
    return { operations: [] }; // passport number (foreign buyer)
  return {
    operations: [
      {
        validationAdd: {
          errors: [
            {
              message:
                "한국 배송 주문은 개인통관고유부호(PCCC, P+숫자 12자리) 또는 여권번호 입력이 필요합니다.",
              // Singular localizedField + uppercase key: the only form
              // Shopify renders under the field (plural silently drops
              // the message while still blocking -- Shopify support
              // confirmed 2026-07-30). Verify in a real checkout after
              // deploy; if the message does not render, use "$.cart".
              target: "$.cart.localizedField.SHIPPING_CREDENTIAL_KR",
            },
          ],
        },
      },
    ],
  };
}
