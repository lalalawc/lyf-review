// Canonical template filename alias (current Shopify CLI template
// names the handler file cart_validations_generate_run.js). Logic
// lives in run.js; keep a single implementation.
export { run, run as cartValidationsGenerateRun } from "./run.js";
