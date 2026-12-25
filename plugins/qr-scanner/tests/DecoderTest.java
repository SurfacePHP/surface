package dev.surfacephp.plugins.scanner;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.MultiFormatWriter;
import com.google.zxing.common.BitMatrix;

public final class DecoderTest {
    public static void main(String[] args) throws Exception {
        check(BarcodeFormat.QR_CODE, "surfacego://connect?server=test&token=abc");
        check(BarcodeFormat.CODE_128, "SurfacePHP-123");
        check(BarcodeFormat.EAN_13, "4006381333931");
        if (Decoder.read(new byte[640 * 480], 640, 480, true) != null) {
            throw new AssertionError("Unexpected result on blank frame");
        }
    }

    private static void check(BarcodeFormat format, String value) throws Exception {
        int w = 640, h = 480;
        BitMatrix code = new MultiFormatWriter().encode(value, format, w, h);
        byte[] frame = new byte[w * h];
        byte[] rotated = new byte[w * h];
        for (int y = 0; y < h; y++) {
            for (int x = 0; x < w; x++) {
                byte pixel = (byte) (code.get(x, y) ? 0 : 255);
                frame[y * w + x] = pixel;
                rotated[x * h + h - 1 - y] = pixel;
            }
        }
        String qr = Decoder.read(frame, w, h, false);
        if (format == BarcodeFormat.QR_CODE ? !value.equals(qr) : qr != null) {
            throw new AssertionError("QR-only mode: " + format);
        }
        if (!value.equals(Decoder.read(frame, w, h, true))
                || !value.equals(Decoder.read(rotated, h, w, true))) {
            throw new AssertionError("Barcode mode: " + format);
        }
        if (format == BarcodeFormat.QR_CODE) {
            for (int i = 0; i < frame.length; i++) frame[i] = (byte) ~frame[i];
            if (!value.equals(Decoder.read(frame, w, h, false))) {
                throw new AssertionError("Inverted terminal QR");
            }
        }
    }
}
