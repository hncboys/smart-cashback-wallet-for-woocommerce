((window, document, $) => {
  "use strict";

  const productNotice = () =>
    document.querySelector("[data-wcscw-product-notice]");

  $("form.variations_form")
    .on("found_variation", (_event, variation) => {
      const current = productNotice();
      if (variation?.wcscw_cashback_html) {
        if (current) current.outerHTML = variation.wcscw_cashback_html;
        else {
          document
            .querySelector("form.variations_form")
            ?.insertAdjacentHTML("beforebegin", variation.wcscw_cashback_html);
        }
      } else if (current) {
        current.hidden = true;
      }
    })
    .on("reset_data hide_variation", () => {
      const current = productNotice();
      if (current) current.hidden = true;
    });

  let cartEstimateRequest = 0;
  const refreshCartEstimate = async () => {
    const root = document.querySelector("[data-wcscw-cart-estimate]");
    const amount = root?.querySelector("[data-wcscw-cart-amount]");
    if (!root || !amount || !wcscwFrontend?.cartNonce) return;

    const request = ++cartEstimateRequest;
    const body = new URLSearchParams({
      action: "wcscw_cart_cashback_estimate",
      nonce: wcscwFrontend.cartNonce,
    });

    try {
      const response = await fetch(wcscwFrontend.ajaxUrl, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body,
      });
      const result = await response.json();
      if (
        request === cartEstimateRequest &&
        result.success &&
        result.data?.formatted_amount
      ) {
        amount.innerHTML = result.data.formatted_amount;
      }
    } catch {
      // WooCommerce will trigger another totals refresh after a transient failure.
    }
  };

  $(document).on(
    "updated_cart_totals updated_checkout updated_wc_div wc_fragments_refreshed",
    refreshCartEstimate,
  );

  document.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-wcscw-copy-coupon]");
    if (!button) return;
    const code = button
      .closest("[data-wcscw-order-result]")
      ?.querySelector("[data-wcscw-copy-value]")?.textContent;
    if (!code) return;
    await navigator.clipboard?.writeText(code);
    button.textContent = wcscwFrontend?.copied ?? "";
  });

  const poll = async (root, attempt = 0) => {
    if (attempt >= 12 || root.dataset.poll !== "1") return;
    const body = new URLSearchParams({
      action: "wcscw_order_cashback_status",
      nonce: root.dataset.nonce || "",
      order_id: root.dataset.orderId || "",
      order_key: root.dataset.orderKey || "",
    });
    try {
      const response = await fetch(wcscwFrontend.ajaxUrl, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body,
      });
      const result = await response.json();
      if (result.success && result.data?.html) {
        const wrapper = document.createElement("div");
        wrapper.innerHTML = result.data.html;
        const replacement = wrapper.firstElementChild;
        root.replaceWith(replacement);
        if (
          ["pending", "processing", "pending_order_status", "pending_processing", "pending_holding_period"].includes(
            result.data.status,
          )
        ) {
          window.setTimeout(() => poll(replacement, attempt + 1), 5000);
        }
        return;
      }
    } catch {
      // A transient polling error is retried within the bounded attempt count.
    }
    window.setTimeout(() => poll(root, attempt + 1), 5000);
  };

  document
    .querySelectorAll('[data-wcscw-order-result][data-poll="1"]')
    .forEach((root) => window.setTimeout(() => poll(root), 5000));
})(window, document, jQuery);
