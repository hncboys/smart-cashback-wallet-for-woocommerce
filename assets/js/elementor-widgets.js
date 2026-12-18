// Loaded only on pages that contain an integrated cashback widget.
document.addEventListener("click", async (event) => {
  const button = event.target.closest("[data-wcscw-copy-coupon]");
  if (!button) return;
  const value = button.parentElement?.querySelector("[data-wcscw-copy-value]")?.textContent;
  if (!value) return;
  await navigator.clipboard?.writeText(value);
  button.textContent = window.wcscwElementor?.copied ?? "";
});
