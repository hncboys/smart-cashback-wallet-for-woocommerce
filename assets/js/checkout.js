(($) => {
  "use strict";
  const messageText = (source, key) => {
    if (source?.messages && Object.prototype.hasOwnProperty.call(source.messages, key))
      return source.messages[key];
    if (wcscwCheckout.messages && Object.prototype.hasOwnProperty.call(wcscwCheckout.messages, key))
      return wcscwCheckout.messages[key];
    return "";
  };
  const numericValue = (value) => {
    const digits = {
      "۰": "0", "۱": "1", "۲": "2", "۳": "3", "۴": "4",
      "۵": "5", "۶": "6", "۷": "7", "۸": "8", "۹": "9",
      "٠": "0", "١": "1", "٢": "2", "٣": "3", "٤": "4",
      "٥": "5", "٦": "6", "٧": "7", "٨": "8", "٩": "9",
    };
    return Number(
      String(value)
        .replace(/[۰-۹٠-٩]/g, (digit) => digits[digit])
        .replace(/[٬،,\s]/g, "")
        .replace(/[^0-9.-]/g, ""),
    );
  };
  const update = (root, amount, enabled = true) => {
    const message = root.querySelector("[data-wcscw-message]");
    root.classList.add("is-loading");
    const blockUpdate = window.wc?.blocksCheckout?.extensionCartUpdate;
    if (
      blockUpdate &&
      root.closest(".wp-block-woocommerce-checkout")
    ) {
      blockUpdate({ namespace: "wcscw", data: { amount, enabled } })
        .then(() => {
          message.textContent = enabled
            ? messageText(null, "applied")
            : messageText(null, "removed");
          root.classList.toggle("is-active", enabled);
          message.classList.remove("is-error");
        })
        .catch((error) => {
          message.textContent = error?.message || wcscwCheckout.error;
          message.classList.add("is-error");
        })
        .finally(() => root.classList.remove("is-loading"));
      return;
    }
    $.post(wcscwCheckout.ajaxUrl, {
      action: "wcscw_wallet_usage",
      nonce: wcscwCheckout.nonce,
      amount,
      enabled: enabled ? "1" : "",
    })
      .done((response) => {
        message.textContent = response.data?.message || wcscwCheckout.error;
        message.classList.toggle("is-error", !response.success);
        if (response.success) {
          const input = root.querySelector("[data-wcscw-amount]");
          const selected = root.querySelector("[data-wcscw-selected]");
          if (input) input.value = response.data.amount;
          if (selected && response.data.amountHtml)
            selected.innerHTML = response.data.amountHtml;
          root.classList.toggle("is-active", Number(response.data.amount) > 0);
          $(document.body).trigger("update_checkout");
        }
      })
      .fail((xhr) => {
        message.textContent =
          xhr.responseJSON?.data?.message || wcscwCheckout.error;
        message.classList.add("is-error");
      })
      .always(() => root.classList.remove("is-loading"));
  };
  document.addEventListener("click", (event) => {
    if (event.target.matches("[data-wcscw-coupon-apply]")) {
      const root = event.target.closest("[data-wcscw-coupon]");
      const message = root.querySelector("[data-wcscw-coupon-message]");
      const phone = root.querySelector("[data-wcscw-coupon-phone]").value;
      const blockUpdate = window.wc?.blocksCheckout?.extensionCartUpdate;
      if (!blockUpdate) return;
      root.classList.add("is-loading");
      blockUpdate({ namespace: "wcscw-guest-coupon", data: { phone } })
        .then(() => {
          const validationStore = window.wc?.wcBlocksData?.validationStore;
          if (validationStore)
            window.wp.data
              .dispatch(validationStore)
              .clearValidationError("wcscw-guest-coupon-phone");
          message.textContent = messageText(null, "couponApplied");
          message.classList.remove("is-error");
        })
        .catch((error) => {
          const validationStore = window.wc?.wcBlocksData?.validationStore;
          if (validationStore)
            window.wp.data.dispatch(validationStore).setValidationErrors({
              "wcscw-guest-coupon-phone": {
                message: error?.message || wcscwCheckout.error,
                hidden: false,
              },
            });
          message.textContent = error?.message || wcscwCheckout.error;
          message.classList.add("is-error");
        })
        .finally(() => root.classList.remove("is-loading"));
      return;
    }
    const root = event.target.closest("[data-wcscw-wallet]");
    if (!root) return;
    const input = root.querySelector("[data-wcscw-amount]");
    const stepButton = event.target.closest(
      "[data-wcscw-plus], [data-wcscw-minus]",
    );
    if (stepButton && !stepButton.hasAttribute("data-wcscw-react-control")) {
      const direction = stepButton.hasAttribute("data-wcscw-plus") ? 1 : -1;
      const current = numericValue(input.value) || 0;
      const step = numericValue(input.dataset.step) || 1;
      const maximum = numericValue(input.max) || 0;
      input.value = String(Math.max(0, Math.min(maximum, current + direction * step)));
    }
    const maxButton = event.target.closest("[data-wcscw-max]");
    if (maxButton) {
      input.value = input.max;
      if (maxButton.hasAttribute("data-wcscw-direct-apply"))
        update(root, input.max, numericValue(input.max) > 0);
    }
    if (event.target.matches("[data-wcscw-apply]")) {
      const enabled = numericValue(input.value) > 0;
      update(root, enabled ? input.value : "0", enabled);
    }
    if (event.target.closest("[data-wcscw-remove]")) {
      const toggle = root.querySelector("[data-wcscw-enable]");
      if (toggle) toggle.checked = false;
      update(root, "0", false);
    }
  });
  let classicPhoneTimer;
  $(document.body).on("input change", "#billing_phone", () => {
    window.clearTimeout(classicPhoneTimer);
    classicPhoneTimer = window.setTimeout(
      () => $(document.body).trigger("update_checkout"),
      350,
    );
  });
  document.addEventListener("change", (event) => {
    if (!event.target.matches("[data-wcscw-enable]")) return;
    const root = event.target.closest("[data-wcscw-wallet]");
    if (root.dataset?.wcscwCanUse === "no") {
      event.target.checked = false;
      return;
    }
    const input = root.querySelector("[data-wcscw-amount]");
    const selected = numericValue(input.value) > 0 ? input.value : input.max;
    const enabled = event.target.checked && numericValue(selected) > 0;
    if (!enabled) event.target.checked = false;
    update(root, enabled ? selected : "0", enabled);
  });
  const registerBlockWallet = () => {
    const registerPlugin = window.wp?.plugins?.registerPlugin;
    const createElement = window.wp?.element?.createElement;
    const useEffect = window.wp?.element?.useEffect;
    const useState = window.wp?.element?.useState;
    const useSelect = window.wp?.data?.useSelect;
    const OrderMeta = window.wc?.blocksCheckout?.ExperimentalOrderMeta;
    const cartStore = window.wc?.wcBlocksData?.cartStore || "wc/store/cart";
    const validationStore = window.wc?.wcBlocksData?.validationStore;
    const data = wcscwCheckout.block;
    if (
      !registerPlugin ||
      !createElement ||
      !useSelect ||
      !OrderMeta ||
      (!data?.enabled && !data?.pendingCoupon)
    )
      return;
    const html = (value) => ({ __html: value });
    const useLiveData = () =>
      useSelect((select) => {
        try {
          return select(cartStore).getCartData()?.extensions?.wcscw || null;
        } catch {
          return null;
        }
      }, []);
    const WalletStepper = ({ current, amount, setAmount }) => {
      const disabled =
        current.mode === "full_only" || current.canUseForOrder === false;
      const adjust = (direction) => {
        const next = Math.max(
          0,
          Math.min(
            numericValue(current.maximum) || 0,
            (numericValue(amount) || 0) +
              direction * (numericValue(current.step) || 1),
          ),
        );
        setAmount(String(next));
      };
      return (
      createElement(
        "div",
        { className: "wcscw-wallet-stepper", "data-wcscw-stepper": true },
        createElement(
          "button",
          {
            type: "button",
            disabled,
            onClick: () => adjust(-1),
            "data-wcscw-minus": true,
            "data-wcscw-react-control": true,
            "aria-label": messageText(current, "decrease"),
          },
          "−",
        ),
        createElement("input", {
          type: "number",
          "aria-label": messageText(current, "amount"),
          min: "0",
          max: current.maximum,
          step: current.step || "1",
          "data-step": current.step || "1",
          value: amount,
          disabled,
          onChange: (event) => setAmount(event.target.value),
          "data-wcscw-amount": true,
        }),
        createElement(
          "button",
          {
            type: "button",
            disabled,
            onClick: () => adjust(1),
            "data-wcscw-plus": true,
            "data-wcscw-react-control": true,
            "aria-label": messageText(current, "increase"),
          },
          "+",
        ),
      )
      );
    };
    const Wallet = () => {
      const current = { ...data, ...(useLiveData() || {}) };
      const canUseForOrder =
        current.canUseForOrder !== false && numericValue(current.maximum) > 0;
      const [amount, setAmount] = useState(
        Number(current.selected) > 0 ? current.selected : current.maximum,
      );
      useEffect(() => {
        setAmount(
          Number(current.selected) > 0 ? current.selected : current.maximum,
        );
      }, [current.selected, current.maximum]);
      const showFacts = [
        "showAvailable",
        "showOrderTotal",
        "showMaximum",
        "showSelected",
        "showRemaining",
      ].some((key) => current[key] !== false);
      const showAmountControls = current.showAmountControls !== false;
      const showUseAll =
        current.mode !== "full_only" && current.showUseAll !== false;
      const showApply = current.mode !== "full_only" && showAmountControls;
      const showRemove = current.showRemove !== false;
      const showActions = showUseAll || showApply || showRemove;
      return createElement(
        "section",
        {
          className: `wcscw-ui wcscw-wallet-use ${
            Number(current.selected) > 0 ? "is-active" : ""
          }`,
          dir: "rtl",
          "data-wcscw-wallet": true,
          "data-wcscw-mode": current.mode,
          "data-wcscw-can-use": canUseForOrder ? "yes" : "no",
        },
        createElement(
          "header",
          null,
          createElement(
            "div",
            null,
            createElement("b", null, messageText(current, "blockTitle")),
            createElement(
              "small",
              null,
              messageText(current, "blockNote"),
            ),
          ),
          createElement(
            "label",
            { className: "wcscw-wallet-use__toggle" },
            createElement("input", {
              type: "checkbox",
              checked: Number(current.selected) > 0,
              disabled: !canUseForOrder,
              onChange: () => {},
              "data-wcscw-enable": true,
            }),
            createElement("span", null, messageText(current, "activate")),
          ),
        ),
        showFacts && createElement(
          "div",
          { className: "wcscw-wallet-use__facts" },
          current.showAvailable !== false && createElement(
            "span",
            null,
            `${messageText(current, "available")} `,
            createElement("strong", {
              dangerouslySetInnerHTML: html(current.availableHtml),
            }),
          ),
          current.showOrderTotal !== false && createElement(
            "span",
            null,
            `${messageText(current, "orderTotal")} `,
            createElement("strong", {
              dangerouslySetInnerHTML: html(current.payableHtml),
            }),
          ),
          current.showMaximum !== false && createElement(
            "span",
            null,
            `${messageText(current, "maximum")} `,
            createElement("strong", {
              dangerouslySetInnerHTML: html(current.maximumHtml),
            }),
          ),
          current.showSelected !== false && createElement(
            "span",
            null,
            `${messageText(current, "selected")} `,
            createElement("strong", {
              dangerouslySetInnerHTML: html(current.selectedHtml),
            }),
          ),
          current.showRemaining !== false && createElement(
            "span",
            null,
            `${messageText(current, "remaining")} `,
            createElement("strong", {
              dangerouslySetInnerHTML: html(current.remainingHtml),
            }),
          ),
        ),
        !showAmountControls && createElement("input", {
          type: "hidden",
          value: amount,
          max: current.maximum,
          "data-step": current.step || "1",
          "data-wcscw-amount": true,
        }),
        (showAmountControls || current.showHelper !== false || showActions) && createElement(
          "div",
          { className: "wcscw-wallet-use__controls" },
          showAmountControls && createElement(
            "label",
            null,
            createElement("span", null, messageText(current, "amount")),
            createElement(WalletStepper, { current, amount, setAmount }),
          ),
          current.showHelper !== false && createElement(
            "small",
            { className: "wcscw-wallet-use__hint" },
            current.mode === "full_only"
              ? messageText(current, "helperFull")
              : current.mode === "custom"
              ? messageText(current, "helperCustom")
              : messageText(current, "helperAutomatic"),
          ),
          showActions && createElement(
            "div",
            { className: "wcscw-wallet-use__actions" },
            showUseAll && createElement(
              "button",
              {
                type: "button",
                className: "button",
                onClick: (event) => {
                  if (!canUseForOrder) return;
                  setAmount(current.maximum);
                  if (!showAmountControls)
                    update(
                      event.currentTarget.closest("[data-wcscw-wallet]"),
                      current.maximum,
                      Number(current.maximum) > 0,
                    );
                },
                "data-wcscw-max": true,
              },
              messageText(current, "useAll"),
            ),
            showApply && createElement(
              "button",
              {
                type: "button",
                className: "button button-primary",
                disabled: !canUseForOrder,
                "data-wcscw-apply": true,
              },
              messageText(current, "apply"),
            ),
            showRemove && createElement(
              "button",
              {
                type: "button",
                className: "wcscw-wallet-remove",
                "data-wcscw-remove": true,
              },
              createElement(
                "span",
                { className: "wcscw-wallet-remove__icon", "aria-hidden": true },
                "↺",
              ),
              createElement(
                "span",
                null,
                current.removeLabel ?? "",
              ),
            ),
          ),
        ),
        current.showPayable !== false && createElement(
          "div",
          {
            className: "wcscw-wallet-use__payable",
            "data-wcscw-payable": true,
            "aria-live": "polite",
          },
          createElement("span", null, messageText(current, "payable")),
          createElement("strong", {
            dangerouslySetInnerHTML: html(current.remainingHtml),
          }),
        ),
        createElement("p", {
          className: "wcscw-wallet-use__message",
          "data-wcscw-message": true,
          "aria-live": "polite",
        }),
      );
    };
    const CouponPrompt = () => {
      const billingPhone = useSelect((select) => {
        try {
          const cart = select(cartStore).getCartData();
          return cart?.billing_address?.phone || cart?.billingAddress?.phone || "";
        } catch {
          return "";
        }
      }, []);
      const [phone, setPhone] = useState(billingPhone);
      useEffect(() => {
        if (billingPhone) setPhone(billingPhone);
      }, [billingPhone]);
      useEffect(() => {
        if (!validationStore) return undefined;
        const validation = window.wp.data.dispatch(validationStore);
        const errorId = "wcscw-guest-coupon-phone";
        if (numericValue(phone) <= 0) {
          validation.setValidationErrors({
            [errorId]: {
              message: messageText(data, "guestPhonePrompt"),
              hidden: true,
            },
          });
        } else {
          validation.clearValidationError(errorId);
        }
        return () => validation.clearValidationError(errorId);
      }, [phone]);
      return createElement(
        "section",
        {
          className: "wcscw-ui wcscw-wallet-use",
          dir: "rtl",
          "data-wcscw-coupon": true,
        },
        createElement("b", null, messageText(data, "guestTitle")),
        createElement(
          "small",
          null,
          messageText(data, "guestNote"),
        ),
        createElement("input", {
          type: "tel",
          inputMode: "tel",
          placeholder: "09xxxxxxxxx",
          value: phone,
          onChange: (event) => {
            setPhone(event.target.value);
            if (validationStore)
              window.wp.data
                .dispatch(validationStore)
                .clearValidationError("wcscw-guest-coupon-phone");
          },
          "data-wcscw-coupon-phone": true,
        }),
        createElement(
          "button",
          {
            type: "button",
            className: "button button-primary",
            "data-wcscw-coupon-apply": true,
          },
          messageText(data, "guestApply"),
        ),
        createElement("p", {
          "data-wcscw-coupon-message": true,
          "aria-live": "polite",
        }),
      );
    };
    const BlockContent = () => {
      const current = { ...data, ...(useLiveData() || {}) };
      return (
        createElement(
          OrderMeta,
          null,
          current.enabled ? createElement(Wallet, null) : null,
          current.pendingCoupon ? createElement(CouponPrompt, null) : null,
        )
      );
    };
    registerPlugin("wcscw-wallet", {
      render: () => createElement(BlockContent, null),
      scope: "woocommerce-checkout",
    });
  };
  registerBlockWallet();
})(jQuery);
