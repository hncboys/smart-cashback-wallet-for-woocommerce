(() => {
  "use strict";

  const syncVariationCashback = (card, changedControl = null) => {
    const inherit = card.querySelector("[data-wcscw-variation-inherit]");
    const enabled = card.querySelector("[data-wcscw-variation-enabled]");
    const settings = card.querySelector("[data-wcscw-variation-settings]");
    const status = card.querySelector("[data-wcscw-variation-status]");
    if (!inherit || !enabled || !settings || !status) return;

    if (changedControl === inherit && inherit.checked) enabled.checked = false;
    if (changedControl === enabled && enabled.checked) inherit.checked = false;

    const state = enabled.checked ? "independent" : inherit.checked ? "inherited" : "disabled";
    card.dataset.wcscwVariationState = state;
    settings.hidden = state !== "independent";
    settings.setAttribute("aria-hidden", state === "independent" ? "false" : "true");
    status.textContent =
      state === "independent"
        ? "کش‌بک مستقل"
        : state === "inherited"
          ? "ارث‌بری از محصول مادر"
          : "کش‌بک غیرفعال";
  };

  const initializeVariationCashback = (scope = document) => {
    scope.querySelectorAll?.("[data-wcscw-variation-cashback]").forEach((card) => {
      syncVariationCashback(card);
    });
  };

  document.addEventListener("change", (event) => {
    const control = event.target.closest?.(
      "[data-wcscw-variation-inherit],[data-wcscw-variation-enabled]",
    );
    const card = control?.closest("[data-wcscw-variation-cashback]");
    if (card) syncVariationCashback(card, control);
  });
  initializeVariationCashback();
  if (window.jQuery) {
    window.jQuery(document.body).on(
      "woocommerce_variations_loaded woocommerce_variations_added",
      () => initializeVariationCashback(),
    );
  }

  const root = document.querySelector(".wcscw-admin");
  if (!root) return;

  const messageSearch = root.querySelector("[data-wcscw-message-search]");
  if (messageSearch) {
    const fields = [...root.querySelectorAll(".wcscw-message-field")];
    const sections = [...root.querySelectorAll(".wcscw-message-section")];
    const result = root.querySelector("[data-wcscw-message-search-result]");
    const filterMessages = () => {
      const query = messageSearch.value.trim().toLocaleLowerCase("fa");
      let visible = 0;
      fields.forEach((field) => {
        const textarea = field.querySelector("textarea");
        const haystack = `${field.textContent} ${textarea?.value || ""}`.toLocaleLowerCase("fa");
        const matches = !query || haystack.includes(query);
        field.hidden = !matches;
        if (matches) visible += 1;
      });
      sections.forEach((section) => {
        section.hidden = !section.querySelector(".wcscw-message-field:not([hidden])");
      });
      if (result) result.textContent = query ? `${visible} متن پیدا شد.` : "همه متن‌های قابل‌نمایش فهرست شده‌اند.";
    };
    messageSearch.addEventListener("input", filterMessages);
  }

  const expiryPolicy = root.querySelector("[data-wcscw-expiry-policy]");
  if (expiryPolicy) {
    const daysField = root.querySelector("[data-wcscw-expiry-days]");
    const customField = root.querySelector("[data-wcscw-expiry-custom]");
    const setFieldVisibility = (field, visible) => {
      if (!field) return;
      field.hidden = !visible;
      field.querySelectorAll("input,select").forEach((control) => {
        control.disabled = !visible;
        if (control.name === "custom_date") control.required = visible;
      });
    };
    const updateExpiryPolicyFields = () => {
      setFieldVisibility(
        daysField,
        expiryPolicy.value === "created" || expiryPolicy.value === "migration",
      );
      setFieldVisibility(customField, expiryPolicy.value === "custom");
    };
    expiryPolicy.addEventListener("change", updateExpiryPolicyFields);
    updateExpiryPolicyFields();
  }

  if (window.jQuery?.fn?.selectWoo) {
    root.querySelectorAll(".wcscw-category-search").forEach((categorySearch) => {
      window.jQuery(categorySearch).selectWoo({
        width: "100%",
        minimumInputLength: 1,
        placeholder: categorySearch.dataset.placeholder,
        allowClear: true,
        ajax: {
          url: wcscwAdmin.ajaxUrl,
          dataType: "json",
          delay: 250,
          data: (params) => ({
            action: "wcscw_search_categories",
            security: wcscwAdmin.categoryNonce,
            term: params.term || "",
            page: params.page || 1,
          }),
          processResults: (result) => result,
          cache: true,
        },
        language: {
          inputTooShort: () => "حداقل یک نویسه وارد کنید.",
          searching: () => wcscwAdmin.searching,
          noResults: () => wcscwAdmin.noResults,
        },
      });
    });

    root.querySelectorAll(".wcscw-enhanced-select").forEach((select) => {
      window.jQuery(select).selectWoo({
        width: "100%",
        placeholder: select.dataset.placeholder,
        allowClear: true,
        language: {
          searching: () => wcscwAdmin.searching,
          noResults: () => wcscwAdmin.noResults,
        },
      });
    });

    root.querySelectorAll(".wcscw-state-search").forEach((stateSearch) => {
      const countrySearch = root.querySelector(stateSearch.dataset.countrySelector);
      if (!countrySearch) return;
      const selectedCountries = () => window.jQuery(countrySearch).val() || [];
      window.jQuery(stateSearch).selectWoo({
        width: "100%",
        minimumInputLength: 0,
        placeholder: stateSearch.dataset.placeholder,
        allowClear: true,
        ajax: {
          url: wcscwAdmin.ajaxUrl,
          dataType: "json",
          delay: 200,
          data: (params) => ({
            action: "wcscw_search_states",
            security: wcscwAdmin.stateNonce,
            countries: selectedCountries(),
            term: params.term || "",
          }),
          processResults: (result) => result,
          cache: false,
        },
        language: {
          searching: () => wcscwAdmin.searching,
          noResults: () =>
            selectedCountries().length ? wcscwAdmin.noResults : wcscwAdmin.selectCountry,
        },
      });
      const syncStateAvailability = () => {
        const countries = selectedCountries();
        window.jQuery(stateSearch).val(null).trigger("change");
        stateSearch.disabled = countries.length === 0;
        window.jQuery(stateSearch).trigger("change.select2");
      };
      window
        .jQuery(countrySearch)
        .on("change.wcscwStates", syncStateAvailability);
      const selectedCountriesAtLoad = selectedCountries();
      stateSearch.disabled = selectedCountriesAtLoad.length === 0;
    });
  }

  const printPreset = root.querySelector("#wcscw-print_preset");
  const customPrintFields = [
    "print_orientation",
    "print_width",
    "print_height",
    "print_unit",
    "print_margin",
    "print_padding",
  ];
  const toggleCustomPrintFields = () => {
    const custom = printPreset?.value === "custom";
    customPrintFields.forEach((key) => {
      const field = root.querySelector(`[data-wcscw-field="${key}"]`);
      if (!field) return;
      field.classList.toggle("is-conditionally-hidden", !custom);
      field.setAttribute("aria-hidden", custom ? "false" : "true");
      field.querySelectorAll("input,select").forEach((control) => {
        control.disabled = !custom;
      });
    });
  };
  printPreset?.addEventListener("change", toggleCustomPrintFields);
  toggleCustomPrintFields();

  root.querySelectorAll(".wcscw-switch input").forEach((input) => {
    input.addEventListener("change", () => {
      const label = input.closest(".wcscw-switch")?.querySelector("b");
      if (label)
        label.textContent = input.checked
          ? wcscwAdmin.enabled
          : wcscwAdmin.disabled;
    });
  });

  root.querySelectorAll("[data-wcscw-placeholder]").forEach((button) => {
    button.addEventListener("click", () => {
      const textarea = button
        .closest(".wcscw-field__control")
        ?.querySelector("[data-wcscw-sms-template]");
      if (!textarea) return;
      const start = textarea.selectionStart ?? textarea.value.length;
      const end = textarea.selectionEnd ?? start;
      textarea.setRangeText(button.dataset.wcscwPlaceholder || "", start, end, "end");
      textarea.dispatchEvent(new Event("input", { bubbles: true }));
      textarea.focus();
    });
  });

  const smsSamples = {
    "{customer_name}": "مشتری گرامی",
    "{order_number}": "۱۲۳۴",
    "{cashback_amount}": "۲۵۰٬۰۰۰ تومان",
    "{wallet_balance}": "۷۵۰٬۰۰۰ تومان",
    "{coupon_code}": "CB-8X2K9M",
    "{expiry_date}": "۱۴۰۵/۰۶/۳۰",
    "{amount}": "۱۰۰٬۰۰۰ تومان",
    "{site_name}": "فروشگاه شما",
  };
  root.querySelectorAll("[data-wcscw-sms-template]").forEach((textarea) => {
    const control = textarea.closest(".wcscw-field__control");
    const count = control?.querySelector("[data-wcscw-sms-count]");
    const previewText = control?.querySelector("[data-wcscw-sms-preview]");
    const updateSmsPreview = () => {
      if (count) count.textContent = String([...textarea.value].length);
      if (previewText) {
        previewText.textContent = Object.entries(smsSamples).reduce(
          (message, [placeholder, sample]) =>
            message.split(placeholder).join(sample),
          textarea.value,
        );
      }
    };
    textarea.addEventListener("input", updateSmsPreview);
    updateSmsPreview();
  });

  const copyText = async (value) => {
    if (navigator.clipboard?.writeText) {
      try {
        await navigator.clipboard.writeText(value);
        return true;
      } catch {
        // Some browsers block the Clipboard API on non-HTTPS admin pages.
      }
    }
    const textarea = document.createElement("textarea");
    textarea.value = value;
    textarea.setAttribute("readonly", "");
    textarea.style.position = "fixed";
    textarea.style.opacity = "0";
    document.body.append(textarea);
    textarea.select();
    try {
      return document.execCommand("copy");
    } catch {
      return false;
    } finally {
      textarea.remove();
    }
  };

  root.querySelectorAll("[data-wcscw-copy]").forEach((button) => {
    button.addEventListener("click", async () => {
      const originalText = button.textContent;
      const copied = await copyText(button.dataset.wcscwCopy || "");
      button.textContent = copied ? "کپی شد" : "کپی نشد";
      window.setTimeout(() => {
        button.textContent = originalText;
      }, 1800);
    });
  });

  const preview = root.querySelector("[data-wcscw-preview]");
  const applyPreviewArtwork = (url) => {
    if (!preview || !url) return;
    preview.style.setProperty("--wcscw-artwork", `url("${url}")`);
    const artwork = preview.querySelector(".wcscw-card-artwork");
    if (artwork) artwork.src = url;
  };
  if (preview) {
    const bind = (id, callback) => {
      const input = document.querySelector(id);
      if (!input) return;
      input.addEventListener("input", () => callback(input.value));
    };
    bind("#wcscw-print_title", (value) => {
      preview.querySelector("[data-preview-title]").textContent = value;
    });
    bind("#wcscw-print_message", (value) => {
      preview.querySelector("[data-preview-message]").textContent = value
        .replace("{customer_name}", "مشتری گرامی")
        .replace("{order_number}", "۱۲۳۴");
    });
    bind("#wcscw-print_primary_color", (value) =>
      preview.style.setProperty("--wcscw-primary", value),
    );
    bind("#wcscw-print_text_color", (value) =>
      preview.style.setProperty("--wcscw-text", value),
    );
    bind("#wcscw-print_border_radius", (value) =>
      preview.style.setProperty("--wcscw-radius", `${value || 0}px`),
    );
    bind("#wcscw-print_template", (value) => {
      preview.classList.toggle("wcscw-preview__card--minimal", value === "minimal");
      preview.classList.toggle("wcscw-preview__card--modern", value !== "minimal");
    });
    bind("#wcscw-print_content_mode", (value) => {
      ["full", "content", "variables"].forEach((mode) => {
        preview.classList.toggle(`wcscw-print-page--${mode}`, value === mode);
      });
    });
    bind("#wcscw-print_border_width", (value) => {
      preview.style.borderWidth = `${value || 0}px`;
    });
    bind("#wcscw-print_background_size", (value) => {
      preview.style.backgroundSize = value;
    });
    bind("#wcscw-print_background_repeat", (value) => {
      preview.style.backgroundRepeat = value;
    });
    bind("#wcscw-print_background_position", (value) => {
      preview.style.backgroundPosition = value;
    });
    const updateDimensions = () => {
      const presets = {
        small: [100, 70],
        a6: [105, 148],
        a5: [148, 210],
        business: [85, 55],
      };
      const preset = document.querySelector("#wcscw-print_preset")?.value;
      let [width, height] =
        presets[preset] || [
          Number(document.querySelector("#wcscw-print_width")?.value || 105),
          Number(document.querySelector("#wcscw-print_height")?.value || 148),
        ];
      if (
        preset === "custom" &&
        document.querySelector("#wcscw-print_orientation")?.value ===
        "landscape"
      )
        [width, height] = [height, width];
      preview.style.aspectRatio = `${width} / ${height}`;
      const design = width > height ? "business" : "a6";
      preview.classList.toggle("wcscw-print-page--a6", design === "a6");
      preview.classList.toggle("wcscw-print-page--business", design === "business");
      const artworkControl = root.querySelector(
        `[data-wcscw-media-design="${design}"]`,
      );
      const artworkInput = artworkControl?.querySelector("[data-wcscw-media-id]");
      const artworkUrl =
        artworkInput?.dataset.wcscwMediaUrl ||
        artworkControl?.dataset.wcscwMediaFallback;
      applyPreviewArtwork(artworkUrl);
    };
    [
      "#wcscw-print_preset",
      "#wcscw-print_width",
      "#wcscw-print_height",
      "#wcscw-print_orientation",
    ].forEach((selector) =>
      document.querySelector(selector)?.addEventListener("input", updateDimensions),
    );
    updateDimensions();
    root
      .querySelector("[data-wcscw-preview-print]")
      ?.addEventListener("click", () => {
        const popup = window.open("", "_blank", "width=720,height=720");
        if (!popup) return;
        popup.document.write(
          `<html dir="rtl"><head><title>چاپ آزمایشی</title><style>body{display:grid;place-items:center;font-family:Tahoma;padding:20px}.card{max-width:520px;width:90%;padding:40px;border:2px solid #6d28d9;border-radius:18px;text-align:center}</style></head><body><div class="card">${preview.innerHTML}</div><script>window.onload=()=>window.print()<\/script></body></html>`,
        );
        popup.document.close();
      });
    root
      .querySelector("[data-wcscw-preview-reset]")
      ?.addEventListener("click", () => {
        const defaults = {
          "#wcscw-print_preset": "a6",
          "#wcscw-print_template": "modern",
          "#wcscw-print_orientation": "portrait",
          "#wcscw-print_primary_color": "#6d28d9",
          "#wcscw-print_text_color": "#1f2937",
          "#wcscw-print_border_radius": "18",
          "#wcscw-print_border_width": "2",
          "#wcscw-print_padding": "14",
        };
        Object.entries(defaults).forEach(([selector, value]) => {
          const input = document.querySelector(selector);
          if (!input) return;
          input.value = value;
          input.dispatchEvent(new Event("input", { bubbles: true }));
        });
      });
  }

  root.querySelectorAll("[data-wcscw-media-select]").forEach((mediaSelect) => {
    const control = mediaSelect.closest(
      "[data-wcscw-media-design], .wcscw-field__control",
    );
    const mediaId = control?.querySelector("[data-wcscw-media-id]");
    const mediaPreview = control?.querySelector("[data-wcscw-media-preview]");
    const mediaEmpty = control?.querySelector("[data-wcscw-media-empty]");
    const mediaRemove = control?.querySelector("[data-wcscw-media-remove]");
    const mediaDesign = control?.dataset.wcscwMediaDesign || "";
    const previewMatches = () =>
      preview &&
      mediaDesign &&
      preview.classList.contains(`wcscw-print-page--${mediaDesign}`);
    if (!mediaId || !window.wp?.media) return;
    mediaSelect.addEventListener("click", () => {
      const frame = wp.media({
        title: "انتخاب تصویر کارت",
        library: { type: "image" },
        button: { text: "استفاده از تصویر" },
        multiple: false,
      });
      frame.on("select", () => {
        const image = frame.state().get("selection").first().toJSON();
        mediaId.value = image.id;
        mediaId.dataset.wcscwMediaUrl = image.url;
        mediaSelect.textContent = "تعویض تصویر";
        if (mediaRemove) mediaRemove.disabled = false;
        if (mediaEmpty) mediaEmpty.hidden = true;
        if (mediaPreview) {
          mediaPreview.src = image.sizes?.medium?.url || image.url;
          mediaPreview.hidden = false;
        }
        if (previewMatches()) {
          applyPreviewArtwork(image.url);
        }
      });
      frame.open();
    });
    mediaRemove?.addEventListener("click", () => {
      mediaId.value = "0";
      delete mediaId.dataset.wcscwMediaUrl;
      mediaSelect.textContent = "انتخاب تصویر";
      mediaRemove.disabled = true;
      if (mediaEmpty) mediaEmpty.hidden = false;
      if (mediaPreview) {
        mediaPreview.src = "";
        mediaPreview.hidden = true;
      }
      if (previewMatches() && control.dataset.wcscwMediaFallback) {
        applyPreviewArtwork(control.dataset.wcscwMediaFallback);
      }
    });
  });

  root.querySelectorAll(".wcscw-settings-form").forEach((form) => {
    const providerSelect = form.querySelector("#wcscw-sms_provider");
    const smsModeSelect = form.querySelector("#wcscw-sms_mode");
    const syncProviderFields = () => {
      if (!providerSelect) return;
      form.querySelectorAll("[data-wcscw-sms-providers]").forEach((field) => {
        const providers = (field.dataset.wcscwSmsProviders || "").split(",").filter(Boolean);
        const visible = providers.includes(providerSelect.value);
        field.hidden = !visible;
        field.style.display = visible ? "" : "none";
        field.setAttribute("aria-hidden", visible ? "false" : "true");
      });
    };
    providerSelect?.addEventListener("change", syncProviderFields);
    syncProviderFields();

    const renumberPatternRows = (card) => {
      const rows = [...card.querySelectorAll("[data-wcscw-pattern-row]")];
      rows.forEach((row, index) => {
        const position = index + 1;
        const number = row.querySelector("[data-wcscw-pattern-position]");
        const select = row.querySelector("[data-wcscw-pattern-parameter]");
        const remove = row.querySelector("[data-wcscw-pattern-remove]");
        if (number) number.textContent = String(position);
        if (select) select.setAttribute("aria-label", `پارامتر شماره ${position}`);
        if (remove) remove.setAttribute("aria-label", `حذف پارامتر شماره ${position}`);
      });
      const empty = card.querySelector("[data-wcscw-pattern-empty]");
      if (empty) empty.hidden = rows.length > 0;
    };

    const syncPatternMap = (card) => {
      const map = card.querySelector("[data-wcscw-pattern-map]");
      if (!map) return;
      map.value = [...card.querySelectorAll("[data-wcscw-pattern-parameter]")]
        .map((select) => select.value)
        .filter(Boolean)
        .join(";");
    };

    const clearPatternErrors = (card) => {
      card.querySelectorAll("[data-wcscw-pattern-error]").forEach((error) => {
        error.hidden = true;
      });
      card.querySelector("[data-wcscw-pattern-id]")?.setAttribute("aria-invalid", "false");
    };

    form.querySelectorAll("[data-wcscw-sms-pattern-card]").forEach((card) => {
      const rows = card.querySelector("[data-wcscw-pattern-rows]");
      const template = card.querySelector("[data-wcscw-pattern-row-template]");
      const add = card.querySelector("[data-wcscw-pattern-add]");
      if (!rows || !template || !add) return;

      add.addEventListener("click", () => {
        const fragment = template.content.cloneNode(true);
        rows.append(fragment);
        renumberPatternRows(card);
        syncPatternMap(card);
        rows.lastElementChild?.querySelector("select")?.focus();
      });
      rows.addEventListener("change", (event) => {
        if (event.target.matches("[data-wcscw-pattern-parameter]")) {
          syncPatternMap(card);
          clearPatternErrors(card);
        }
      });
      rows.addEventListener("click", (event) => {
        const remove = event.target.closest("[data-wcscw-pattern-remove]");
        if (!remove) return;
        remove.closest("[data-wcscw-pattern-row]")?.remove();
        renumberPatternRows(card);
        syncPatternMap(card);
        add.focus();
      });
      card.querySelector("[data-wcscw-pattern-id]")?.addEventListener("input", () => {
        clearPatternErrors(card);
      });
      renumberPatternRows(card);
      syncPatternMap(card);
    });

    const syncPatternMode = () => {
      if (!smsModeSelect) return;
      const textOnly = smsModeSelect.value === "text";
      form.querySelectorAll("[data-wcscw-sms-pattern-card]").forEach((card) => {
        card.dataset.wcscwSmsMode = smsModeSelect.value;
        card.classList.toggle("is-disabled", textOnly);
        card.setAttribute("aria-disabled", textOnly ? "true" : "false");
        card.querySelectorAll('input:not([type="hidden"]),select,button').forEach((control) => {
          control.disabled = textOnly;
        });
        const title = card.querySelector("[data-wcscw-pattern-mode-title]");
        const copy = card.querySelector("[data-wcscw-pattern-mode-copy]");
        if (title) {
          title.textContent = textOnly
            ? "پترن در حالت متن عادی استفاده نمی‌شود"
            : smsModeSelect.value === "pattern"
              ? "حالت پترن خدماتی"
              : "حالت ارسال خودکار";
        }
        if (copy) {
          copy.textContent = textOnly
            ? "تنظیمات ذخیره می‌ماند و با تغییر حالت ارسال دوباره در دسترس خواهد بود."
            : smsModeSelect.value === "pattern"
              ? "برای ارسال، واردکردن شناسه پترن و ترتیب دقیق پارامترها ضروری است."
              : "اگر شناسه پترن وارد شده باشد، ارسال خدماتی انجام می‌شود؛ در غیر این صورت متن عادی ارسال خواهد شد.";
        }
      });
    };
    smsModeSelect?.addEventListener("change", syncPatternMode);
    syncPatternMode();

    const validatePatternCards = () => {
      let firstInvalid = null;
      form.querySelectorAll("[data-wcscw-sms-pattern-card]").forEach((card) => {
        clearPatternErrors(card);
        if (smsModeSelect?.value !== "pattern") return;
        const eventSetting = card.dataset.wcscwPatternEventSetting;
        const eventToggle = eventSetting
          ? form.querySelector(`#wcscw-${eventSetting}`)
          : null;
        if (eventToggle && !eventToggle.checked) return;

        const patternId = card.querySelector("[data-wcscw-pattern-id]");
        const patternMap = card.querySelector("[data-wcscw-pattern-map]");
        if (!patternId?.value.trim()) {
          const error = card.querySelector('[data-wcscw-pattern-error="id"]');
          if (error) error.hidden = false;
          patternId?.setAttribute("aria-invalid", "true");
          firstInvalid ||= patternId;
        }
        if (!patternMap?.value.trim()) {
          const error = card.querySelector('[data-wcscw-pattern-error="map"]');
          if (error) error.hidden = false;
          firstInvalid ||= card.querySelector("[data-wcscw-pattern-add]");
        }
      });
      firstInvalid?.focus();
      return !firstInvalid;
    };

    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (!validatePatternCards()) return;
      const button = form.querySelector('button[type="submit"]');
      if (!button) return;
      const originalText = button.textContent;
      button.disabled = true;
      button.textContent = wcscwAdmin.saving;
      const oldToast = root.querySelector(".wcscw-toast");
      if (oldToast) oldToast.remove();
      try {
        const data = new FormData(form);
        data.set("action", "wcscw_save_settings");
        data.set("nonce", wcscwAdmin.nonce);
        const response = await fetch(wcscwAdmin.ajaxUrl, {
          method: "POST",
          credentials: "same-origin",
          body: data,
        });
        const result = await response.json();
        const toast = document.createElement("div");
        toast.className = `wcscw-toast ${result.success ? "wcscw-toast--success" : "wcscw-toast--error"}`;
        toast.setAttribute("role", result.success ? "status" : "alert");
        toast.textContent = result.data?.message || wcscwAdmin.error;
        form.before(toast);
      } catch {
        const toast = document.createElement("div");
        toast.className = "wcscw-toast wcscw-toast--error";
        toast.setAttribute("role", "alert");
        toast.textContent = wcscwAdmin.error;
        form.before(toast);
      } finally {
        button.disabled = false;
        button.textContent = originalText;
      }
    });
  });

  root.querySelectorAll("[data-wcscw-check-all]").forEach((toggle) => {
    const form = toggle.closest("form");
    if (!form) return;
    const boxes = [...form.querySelectorAll('input[name="ids[]"]')];
    toggle.addEventListener("change", () => {
      boxes.forEach((box) => {
        box.checked = toggle.checked;
      });
    });
    boxes.forEach((box) => {
      box.addEventListener("change", () => {
        toggle.checked = boxes.length > 0 && boxes.every((item) => item.checked);
        toggle.indeterminate = boxes.some((item) => item.checked) && !toggle.checked;
      });
    });
  });
})();
