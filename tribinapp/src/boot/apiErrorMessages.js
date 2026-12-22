/**
 * Turn a 422 response body into the list of messages to show the user.
 *
 * The backend uses three shapes, all of which must reach the UI:
 *   1. { message: { FIELD: ["msg", ...] } }            (ReceiveOrderController etc.)
 *   2. { message: "plain text", errors: { docs: [..] } } (DeliveryController guards)
 *   3. { errors: { FIELD: ["msg", ...] } }             (Laravel validation)
 *
 * A payload carrying both a string `message` and an `errors` map is reported
 * once (the string wins) so the same failure is not toasted twice.
 *
 * Kept free of imports so it can be unit-checked without Quasar/axios.
 */
export function messagesFrom422(data) {
  const out = [];
  const push = (v) => {
    if (typeof v === "string" && v.trim() !== "") out.push(v);
  };
  const pushMap = (map) => {
    if (!map || typeof map !== "object") return;
    for (const val of Object.values(map)) {
      if (Array.isArray(val)) val.forEach(push);
      else push(val);
    }
  };

  if (!data) return out;

  if (typeof data === "string") {
    push(data);
  } else if (typeof data.message === "string") {
    push(data.message);
  } else if (data.message && typeof data.message === "object") {
    pushMap(data.message);
  } else if (data.errors && typeof data.errors === "object") {
    pushMap(data.errors);
  }

  return [...new Set(out)];
}
