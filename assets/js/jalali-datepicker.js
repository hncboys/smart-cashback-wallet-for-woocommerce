(() => {
  "use strict";

  const months = [
    "فروردین",
    "اردیبهشت",
    "خرداد",
    "تیر",
    "مرداد",
    "شهریور",
    "مهر",
    "آبان",
    "آذر",
    "دی",
    "بهمن",
    "اسفند",
  ];
  const weekdays = ["ش", "ی", "د", "س", "چ", "پ", "ج"];
  const faDigits = (value) =>
    String(value).replace(/\d/g, (digit) => "۰۱۲۳۴۵۶۷۸۹"[Number(digit)]);
  const pad = (value) => String(value).padStart(2, "0");
  const div = (left, right) => Math.floor(left / right);

  const toJalali = (gy, gm, gd) => {
    const monthDays = [0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    let jy;
    if (gy > 1600) {
      jy = 979;
      gy -= 1600;
    } else {
      jy = 0;
      gy -= 621;
    }
    const gy2 = gm > 2 ? gy + 1 : gy;
    let days =
      365 * gy +
      div(gy2 + 3, 4) -
      div(gy2 + 99, 100) +
      div(gy2 + 399, 400) -
      80 +
      gd;
    for (let index = 0; index < gm; index += 1) days += monthDays[index];
    jy += 33 * div(days, 12053);
    days %= 12053;
    jy += 4 * div(days, 1461);
    days %= 1461;
    if (days > 365) {
      jy += div(days - 1, 365);
      days = (days - 1) % 365;
    }
    return days < 186
      ? [jy, 1 + div(days, 31), 1 + (days % 31)]
      : [jy, 7 + div(days - 186, 30), 1 + ((days - 186) % 30)];
  };

  const isGregorianLeap = (year) =>
    year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);

  const toGregorian = (jy, jm, jd) => {
    jy += 1595;
    let days =
      -355668 +
      365 * jy +
      div(jy, 33) * 8 +
      div((jy % 33) + 3, 4) +
      jd +
      (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);
    let gy = 400 * div(days, 146097);
    days %= 146097;
    if (days > 36524) {
      gy += 100 * div(--days, 36524);
      days %= 36524;
      if (days >= 365) days += 1;
    }
    gy += 4 * div(days, 1461);
    days %= 1461;
    if (days > 365) {
      gy += div(days - 1, 365);
      days = (days - 1) % 365;
    }
    let gd = days + 1;
    const monthDays = [
      0,
      31,
      isGregorianLeap(gy) ? 29 : 28,
      31,
      30,
      31,
      30,
      31,
      31,
      30,
      31,
      30,
      31,
    ];
    let gm = 1;
    while (gm <= 12 && gd > monthDays[gm]) {
      gd -= monthDays[gm];
      gm += 1;
    }
    return [gy, gm, gd];
  };

  const parseGregorian = (value) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2})?$/.exec(value || "");
    return match ? match.slice(1).map(Number) : null;
  };
  const formatTime = (value) => {
    const match = /T(\d{2}):(\d{2})/.exec(value || "");
    return match ? `${match[1]}:${match[2]}` : "";
  };
  const composeValue = (date, time, isDateTime) =>
    isDateTime && date ? `${date}T${time || "00:00"}` : date;
  const jalaliValue = (value) => {
    const gregorian = parseGregorian(value);
    if (!gregorian) return "";
    const [year, month, day] = toJalali(...gregorian);
    return faDigits(`${year}/${pad(month)}/${pad(day)}`);
  };
  const monthLength = (year, month) => {
    if (month <= 6) return 31;
    if (month <= 11) return 30;
    const currentStart = toGregorian(year, 1, 1);
    const nextStart = toGregorian(year + 1, 1, 1);
    const thisYear = Date.UTC(
      currentStart[0],
      currentStart[1] - 1,
      currentStart[2],
    );
    const nextYear = Date.UTC(nextStart[0], nextStart[1] - 1, nextStart[2]);
    return Math.round((nextYear - thisYear) / 86400000) - 336;
  };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = {
      toJalali,
      toGregorian,
      monthLength,
      parseGregorian,
      formatTime,
      composeValue,
    };
  }
  if (typeof document === "undefined") return;

  const sources = document.querySelectorAll("[data-wcscw-jalali-source]");
  if (!sources.length) return;

  const picker = document.createElement("div");
  picker.className = "wcscw-jalali-picker";
  picker.dir = "rtl";
  picker.hidden = true;
  picker.id = "wcscw-jalali-picker";
  picker.setAttribute("role", "dialog");
  picker.setAttribute("aria-label", "انتخاب تاریخ شمسی");
  picker.setAttribute("aria-modal", "false");
  document.body.append(picker);

  let activeSource = null;
  let activeVisible = null;
  let activeTrigger = null;
  let activeTime = null;
  let viewYear = 0;
  let viewMonth = 0;

  const close = (restoreFocus = false) => {
    picker.hidden = true;
    activeTrigger?.setAttribute("aria-expanded", "false");
    if (restoreFocus) activeTrigger?.focus();
    activeSource = null;
    activeVisible = null;
    activeTrigger = null;
    activeTime = null;
  };

  const positionPicker = () => {
    if (!activeVisible) return;
    const rect = activeVisible.getBoundingClientRect();
    const pickerHeight = picker.offsetHeight || 360;
    const top =
      rect.bottom + pickerHeight + 12 < window.innerHeight
        ? rect.bottom + 8
        : Math.max(8, rect.top - pickerHeight - 8);
    const left = Math.min(
      window.innerWidth - picker.offsetWidth - 8,
      Math.max(8, rect.right - picker.offsetWidth),
    );
    picker.style.top = `${top}px`;
    picker.style.left = `${left}px`;
  };

  const setSourceDate = (date) => {
    if (!activeSource) return;
    activeSource.value = composeValue(date, activeTime?.value || "", Boolean(activeTime));
  };

  const render = (focusDay = 0) => {
    const firstGregorian = toGregorian(viewYear, viewMonth, 1);
    const firstWeekday =
      (new Date(firstGregorian[0], firstGregorian[1] - 1, firstGregorian[2]).getDay() +
        1) %
      7;
    const selected = parseGregorian(activeSource?.value || "");
    const selectedJalali = selected ? toJalali(...selected) : null;
    const today = new Date();
    const todayJalali = toJalali(
      today.getFullYear(),
      today.getMonth() + 1,
      today.getDate(),
    );
    const days = monthLength(viewYear, viewMonth);

    picker.innerHTML = `
      <div class="wcscw-jalali-picker__head">
        <button type="button" data-jalali-next aria-label="ماه بعد">‹</button>
        <strong>${months[viewMonth - 1]} ${faDigits(viewYear)}</strong>
        <button type="button" data-jalali-prev aria-label="ماه قبل">›</button>
      </div>
      <div class="wcscw-jalali-picker__weekdays">${weekdays
        .map((day) => `<span>${day}</span>`)
        .join("")}</div>
      <div class="wcscw-jalali-picker__days">
        ${Array.from({ length: firstWeekday }, () => "<span></span>").join("")}
        ${Array.from({ length: days }, (_, index) => {
          const day = index + 1;
          const isSelected =
            selectedJalali?.[0] === viewYear &&
            selectedJalali?.[1] === viewMonth &&
            selectedJalali?.[2] === day;
          const isToday =
            todayJalali[0] === viewYear &&
            todayJalali[1] === viewMonth &&
            todayJalali[2] === day;
          return `<button type="button" data-jalali-day="${day}" aria-selected="${
            isSelected ? "true" : "false"
          }" ${isToday ? 'aria-current="date"' : ""} class="${
            isSelected ? "is-selected" : ""
          } ${isToday ? "is-today" : ""}" aria-label="${faDigits(
            `${viewYear}/${pad(viewMonth)}/${pad(day)}`,
          )}">${faDigits(day)}</button>`;
        }).join("")}
      </div>
      <div class="wcscw-jalali-picker__footer">
        <button type="button" class="button-link" data-jalali-today>امروز</button>
        <button type="button" class="button-link-delete" data-jalali-clear>پاک‌کردن</button>
      </div>`;
    positionPicker();
    window.requestAnimationFrame(() => {
      const target =
        (focusDay &&
          picker.querySelector(`[data-jalali-day="${focusDay}"]`)) ||
        picker.querySelector(".is-selected") ||
        picker.querySelector(".is-today") ||
        picker.querySelector("[data-jalali-day]");
      target?.focus();
    });
  };

  const open = (source, visible, trigger, time = null) => {
    activeSource = source;
    activeVisible = visible;
    activeTrigger = trigger;
    activeTime = time;
    activeTrigger.setAttribute("aria-expanded", "true");
    const current = parseGregorian(source.value);
    const now = new Date();
    const jalali = current
      ? toJalali(...current)
      : toJalali(now.getFullYear(), now.getMonth() + 1, now.getDate());
    [viewYear, viewMonth] = jalali;
    picker.hidden = false;
    render();
  };

  picker.addEventListener("click", (event) => {
    event.stopPropagation();
    const button = event.target.closest("button");
    if (!button || !activeSource || !activeVisible) return;
    if (button.matches("[data-jalali-prev]")) {
      viewMonth -= 1;
      if (viewMonth < 1) {
        viewMonth = 12;
        viewYear -= 1;
      }
      render();
      return;
    }
    if (button.matches("[data-jalali-next]")) {
      viewMonth += 1;
      if (viewMonth > 12) {
        viewMonth = 1;
        viewYear += 1;
      }
      render();
      return;
    }
    if (button.matches("[data-jalali-today]")) {
      const now = new Date();
      const today = toJalali(now.getFullYear(), now.getMonth() + 1, now.getDate());
      [viewYear, viewMonth] = today;
      const gregorian = toGregorian(...today);
      setSourceDate(`${gregorian[0]}-${pad(gregorian[1])}-${pad(gregorian[2])}`);
      activeVisible.value = jalaliValue(activeSource.value);
      activeSource.dispatchEvent(new Event("change", { bubbles: true }));
      close(true);
      return;
    }
    if (button.matches("[data-jalali-clear]")) {
      activeSource.value = "";
      activeVisible.value = "";
      if (activeTime) activeTime.value = "";
      activeSource.dispatchEvent(new Event("change", { bubbles: true }));
      close(true);
      return;
    }
    const day = Number(button.dataset.jalaliDay || 0);
    if (day) {
      const gregorian = toGregorian(viewYear, viewMonth, day);
      setSourceDate(`${gregorian[0]}-${pad(gregorian[1])}-${pad(gregorian[2])}`);
      activeVisible.value = faDigits(
        `${viewYear}/${pad(viewMonth)}/${pad(day)}`,
      );
      activeSource.dispatchEvent(new Event("change", { bubbles: true }));
      close(true);
    }
  });

  let sourceSequence = 0;
  const enhanceSource = (source) => {
    if (source.dataset.wcscwJalaliEnhanced === "1") return;
    source.dataset.wcscwJalaliEnhanced = "1";
    const wrapper = document.createElement("span");
    const dateControl = document.createElement("span");
    wrapper.className = "wcscw-jalali-input-wrap";
    dateControl.className = "wcscw-jalali-date-control";
    const visible = document.createElement("input");
    const trigger = document.createElement("button");
    const isDateTime = source.type === "datetime-local";
    const time = isDateTime ? document.createElement("input") : null;
    source.id ||= `wcscw-jalali-source-${sourceSequence++}`;
    if (isDateTime) wrapper.classList.add("is-datetime");
    visible.type = "text";
    visible.id = `${source.id}-jalali`;
    visible.readOnly = true;
    visible.className = "wcscw-jalali-input";
    visible.placeholder = "انتخاب تاریخ";
    visible.value = jalaliValue(source.value);
    visible.setAttribute(
      "aria-label",
      source.dataset.wcscwDateLabel || "تاریخ شمسی",
    );
    trigger.type = "button";
    trigger.className = "wcscw-jalali-trigger";
    trigger.setAttribute("aria-label", "بازکردن تقویم شمسی");
    trigger.setAttribute("aria-haspopup", "dialog");
    trigger.setAttribute("aria-controls", picker.id);
    trigger.setAttribute("aria-expanded", "false");
    trigger.innerHTML = '<span aria-hidden="true">⌄</span>';
    if (time) {
      time.type = "time";
      time.className = "wcscw-jalali-time";
      time.value = formatTime(source.value);
      time.setAttribute(
        "aria-label",
        `ساعت ${source.dataset.wcscwDateLabel || "تاریخ شمسی"}`,
      );
      time.addEventListener("change", () => {
        const gregorian = parseGregorian(source.value);
        if (!gregorian) return;
        const date = `${gregorian[0]}-${pad(gregorian[1])}-${pad(gregorian[2])}`;
        source.value = composeValue(date, time.value, true);
        source.dispatchEvent(new Event("change", { bubbles: true }));
      });
    }
    source.type = "hidden";
    Array.from(document.getElementsByTagName("label"))
      .filter((label) => label.htmlFor === source.id)
      .forEach((label) => {
        label.htmlFor = visible.id;
      });
    source.before(wrapper);
    dateControl.append(visible, trigger);
    wrapper.append(dateControl);
    if (time) wrapper.append(time);
    wrapper.append(source);
    [visible, trigger].forEach((control) => {
      control.addEventListener("click", (event) => {
        event.stopPropagation();
        open(source, visible, trigger, time);
      });
    });
  };

  sources.forEach(enhanceSource);
  new MutationObserver((mutations) => {
    mutations.forEach((mutation) => {
      mutation.addedNodes.forEach((node) => {
        if (!(node instanceof Element)) return;
        if (node.matches("[data-wcscw-jalali-source]")) enhanceSource(node);
        node
          .querySelectorAll("[data-wcscw-jalali-source]")
          .forEach(enhanceSource);
      });
    });
  }).observe(document.body, { childList: true, subtree: true });

  picker.addEventListener("keydown", (event) => {
    if (event.key === "Escape") {
      event.preventDefault();
      close(true);
      return;
    }
    const dayButton = event.target.closest("[data-jalali-day]");
    if (!dayButton) return;
    const moves = {
      ArrowLeft: 1,
      ArrowRight: -1,
      ArrowDown: 7,
      ArrowUp: -7,
    };
    if (!(event.key in moves)) return;
    event.preventDefault();
    let nextDay = Number(dayButton.dataset.jalaliDay) + moves[event.key];
    if (nextDay < 1) {
      viewMonth -= 1;
      if (viewMonth < 1) {
        viewMonth = 12;
        viewYear -= 1;
      }
      nextDay += monthLength(viewYear, viewMonth);
    } else if (nextDay > monthLength(viewYear, viewMonth)) {
      nextDay -= monthLength(viewYear, viewMonth);
      viewMonth += 1;
      if (viewMonth > 12) {
        viewMonth = 1;
        viewYear += 1;
      }
    }
    render(nextDay);
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !picker.hidden) {
      event.preventDefault();
      close(true);
    }
  });
  document.addEventListener("click", () => close());
  window.addEventListener("resize", positionPicker);
  window.addEventListener("scroll", positionPicker, true);
})();
