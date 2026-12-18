import QRCode from "qrcode";

document.querySelectorAll("[data-wcscw-qr]").forEach((canvas) => {
  const value = canvas.dataset.wcscwQr;
  if (!value) return;
  QRCode.toCanvas(canvas, value, {
    errorCorrectionLevel: "M",
    margin: 2,
    width: 160,
    color: { dark: "#111827", light: "#ffffff" },
  }).catch(() => {
    canvas.hidden = true;
  });
});
