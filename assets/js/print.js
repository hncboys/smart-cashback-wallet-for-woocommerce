(() => {
  "use strict";
  const button = document.querySelector("[data-wcscw-print]");
  if (!button) return;

  const imageReady = Promise.all(
    [...document.images].map((image) =>
      image.complete
        ? Promise.resolve()
        : new Promise((resolve) => {
            image.addEventListener("load", resolve, { once: true });
            image.addEventListener("error", resolve, { once: true });
          }),
    ),
  );
  const fontReady = document.fonts?.ready || Promise.resolve();
  const qrReady = new Promise((resolve) => {
    const canvas = document.querySelector("[data-wcscw-qr]");
    if (!canvas) return resolve();
    let checks = 0;
    const timer = window.setInterval(() => {
      checks += 1;
      try {
        const pixels = canvas
          .getContext("2d")
          ?.getImageData(0, 0, canvas.width, canvas.height).data;
        if ( pixels?.some((value, index) => index % 4 !== 3 && value !== 0) || checks >= 40 ) {
          window.clearInterval(timer);
          resolve();
        }
      } catch {
        window.clearInterval(timer);
        resolve();
      }
    }, 50);
  });

  Promise.all([imageReady, fontReady, qrReady]).then(() => {
    document.documentElement.dataset.printReady = "1";
    button.disabled = false;
    const card = document.querySelector(".wcscw-print-page");
    const debug = document.querySelector("[data-wcscw-print-debug]");
    if (card && debug) {
      const rect = card.getBoundingClientRect();
      const overflow = card.scrollHeight > card.clientHeight + 1 || card.scrollWidth > card.clientWidth + 1;
      const pxWarning = card.dataset.printUnit === "px" ? " هشدار: واحد px در چاپگرها وابسته به DPI است؛ mm پیشنهاد می‌شود." : "";
      debug.textContent = `اندازه تنظیم‌شده: ${card.dataset.printWidth}×${card.dataset.printHeight}${card.dataset.printUnit} | اندازه رندر: ${Math.round(rect.width)}×${Math.round(rect.height)}px | سرریز: ${overflow ? "دارد" : "ندارد"}.${pxWarning}`;
      debug.classList.toggle("has-overflow", overflow);
    }
  });
  button.addEventListener("click", () => window.print());
})();
