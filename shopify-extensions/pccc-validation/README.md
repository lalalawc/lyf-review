# Shopify PCCC Checkout Validation (GPT 8e483a2 #1/#2)

Server-side enforcement theme JS cannot provide. This is a Shopify
Function (cart/checkout validation) ready to deploy with Shopify CLI
into a custom app owned by the store; it is NOT live until deployed
and activated in Shopify admin (Settings > Checkout > validation).
Do not claim Express/direct-checkout is server-enforced before then.

Rule: if any delivery group shipping country is KR, cart attributes
must be ship_country=KR and PCCC_provided=yes (set by the cart gate
after format check; the full PCCC is never stored in cart attributes).
Non-KR delivery is never blocked. This checks the REAL checkout
shipping country, so declaring OTHER in the cart then entering a KR
address at checkout is blocked server-side.

Deploy (owner/Shopify CLI, needs app + store auth):
  shopify app generate extension --template cart_checkout_validation
  copy src/ + shopify.extension.toml, then shopify app deploy,
  activate the validation in admin, test KR/OTHER/Express/direct URL.
