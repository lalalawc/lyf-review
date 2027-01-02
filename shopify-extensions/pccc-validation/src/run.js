// @ts-check
/**
 * Cart/checkout validation (GPT 44c7219 #1/#2): KR shipping requires a
 * format-valid PCCC in Shopify's NATIVE localized field
 * (SHIPPING_CREDENTIAL_KR, the checkout "Additional information" PCCC
 * field). Cart attributes are buyer-forgeable via the Cart API and are
 * NEVER trusted here -- ship_country/PCCC_provided are not even read.
 * Enforced only at CHECKOUT_COMPLETION: earlier steps (cart, address
 * entry) legitimately have no PCCC yet, blocking them would lock the
 * buyer out of the very field they must fill. WHEN DEPLOYED+ACTIVATED
 * validation functions run server-side incl. express checkout; this
 * Function is currently NOT enabled (Basic plan, see README/DEPLOY.md),
 * so no express path is covered by it today.
 * Format only: PCCC P+12 digits, or passport number (foreign buyers
 * without a PCCC enter their passport in this field per Shopify help;
 * GPT 3dbd1f7 P1-2 -- a PCCC-only regex blocked them outright).
 * Passport format is country-varying and shipping country is not the
 * issuing country, so accept the unified rule (GPT 6791bc P2-1,
 * identical both stores): 6-20 alphanumerics with at least one digit
 * (pure-numeric US/GB/RU passports are legal). Format only.
 * Fail-closed on destination (GPT P2-8/P1-5): at CHECKOUT_COMPLETION
 * every delivery group must carry a well-formed countryCode. Missing/
 * empty deliveryGroups, a group without deliveryAddress/countryCode,
 * or a malformed code blocks checkout -- unknown destination is NOT
 * treated as non-KR. Only groups that are ALL explicitly non-KR pass
 * without a PCCC; any KR group requires the field above.
 * @param {{buyerJourney?:{step?:string},cart:{localizedFields?:Array<{key?:string,value?:string}>,
 *   deliveryGroups?:Array<{deliveryAddress?:{countryCode?:string}}>}}} input
 */
function block(message, target) {
  return {
    operations: [
      { validationAdd: { errors: [{ message, target }] } },
    ],
  };
}

export function run(input) {
  const step = input && input.buyerJourney && input.buyerJourney.step;
  if (step !== "CHECKOUT_COMPLETION") return { operations: [] };
  const cart = (input && input.cart) || {};
  const groups = Array.isArray(cart.deliveryGroups) ? cart.deliveryGroups : null;
  // Fail-closed: no delivery groups at completion means the destination
  // is unknown (address not supplied / input shape changed), not non-KR.
  if (!groups || groups.length === 0) {
    return block(
      "배송 국가를 확인할 수 없습니다. 배송 주소를 확인한 뒤 다시 시도해 주세요.",
      "$.cart"
    );
  }
  const countries = groups.map((g) => {
    const code = g && g.deliveryAddress && g.deliveryAddress.countryCode;
    return typeof code === "string" ? code.trim().toUpperCase() : "";
  });
  if (countries.some((c) => !/^[A-Z]{2}$/.test(c))) {
    return block(
      "배송 국가를 확인할 수 없습니다. 배송 주소를 확인한 뒤 다시 시도해 주세요.",
      "$.cart"
    );
  }
  if (!countries.includes("KR")) return { operations: [] }; // explicit non-KR
  const fields = Array.isArray(cart.localizedFields) ? cart.localizedFields : [];
  const pccc = fields.find((f) => f && f.key === "SHIPPING_CREDENTIAL_KR");
  const value = pccc && typeof pccc.value === "string"
    ? pccc.value.trim().toUpperCase() : "";
  if (/^P[0-9]{12}$/.test(value)) return { operations: [] };
  if (/^[A-Z0-9]{6,20}$/.test(value) && /[0-9]/.test(value))
    return { operations: [] }; // passport number (foreign buyer)
  // Singular localizedField + uppercase key: the only form Shopify
  // renders under the field (plural silently drops the message while
  // still blocking -- Shopify support confirmed 2026-07-30). Verify in
  // a real checkout after deploy; if the message does not render, use
  // "$.cart".
  return block(
    "한국 배송 주문은 개인통관고유부호(PCCC, P+숫자 12자리) 또는 여권번호 입력이 필요합니다.",
    "$.cart.localizedField.SHIPPING_CREDENTIAL_KR"
  );
}
