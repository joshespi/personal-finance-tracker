import QRCode from 'qrcode';

document.querySelectorAll('canvas[data-qr]').forEach((canvas) => {
    QRCode.toCanvas(canvas, canvas.dataset.qr, {
        width: 200,
        margin: 2,
    });
});
