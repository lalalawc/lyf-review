// @ts-check
/**
 * Cart/checkout validation: KR shipping requires the cart PCCC gate
 * to have run (ship_country=KR + PCCC_provided=yes). Full PCCC is
 * never stored in cart attributes. Non-KR is never blocked.
 * @param {{cart:{shipCountry?:{value?:string},pcccProvided?:{value?:string},
 *   deliveryGroups?:Array<{deliveryAddress?:{countryCode?:string}}>}}} input
 */
export function run(input) {
  const cart = (input && input.cart) || {};
  const groups = Array.isArray(cart.deliveryGroups) ? cart.deliveryGroups : [];
  const shipsToKR = groups.some(
    (g) => g && g.deliveryAddress && g.deliveryAddress.countryCode === "KR"
  );
  if (!shipsToKR) return { operations: [] };
  const ok =
    cart.shipCountry && cart.shipCountry.value === "KR" &&
    cart.pcccProvided && cart.pcccProvided.value === "yes";
  if (ok) return { operations: [] };
  return {
    operations: [
      {
        validationAdd: {
          errors: [
            {
              message:
                "한국 배송 주문은 장바구니에서 개인통관고유부호(PCCC) 확인이 필요합니다. 장바구니로 돌아가 입력해 주세요.",
              target: "cart",
            },
          ],
        },
      },
    ],
  };
}
