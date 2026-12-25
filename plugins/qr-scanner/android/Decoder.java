package dev.surfacephp.plugins.scanner;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.BinaryBitmap;
import com.google.zxing.DecodeHintType;
import com.google.zxing.MultiFormatReader;
import com.google.zxing.NotFoundException;
import com.google.zxing.PlanarYUVLuminanceSource;
import com.google.zxing.common.HybridBinarizer;
import java.util.Collections;
import java.util.EnumMap;
import java.util.Map;

final class Decoder {
    static String read(byte[] frame, int width, int height, boolean allFormats) {
        Map<DecodeHintType, Object> hints = new EnumMap<>(DecodeHintType.class);
        if (!allFormats) {
            hints.put(DecodeHintType.POSSIBLE_FORMATS, Collections.singletonList(BarcodeFormat.QR_CODE));
        }
        hints.put(DecodeHintType.TRY_HARDER, true);
        hints.put(DecodeHintType.ALSO_INVERTED, true);
        PlanarYUVLuminanceSource source = new PlanarYUVLuminanceSource(
            frame, width, height, 0, 0, width, height, false);
        MultiFormatReader reader = new MultiFormatReader();
        try {
            return reader.decode(new BinaryBitmap(new HybridBinarizer(source)), hints).getText();
        } catch (NotFoundException missed) {
            if (!allFormats) return null;
        }
        // A portrait phone typically delivers landscape sensor frames.
        byte[] rotated = new byte[width * height];
        for (int y = 0; y < height; y++) {
            for (int x = 0; x < width; x++) {
                rotated[x * height + height - 1 - y] = frame[y * width + x];
            }
        }
        return readRotated(rotated, height, width, reader);
    }

    private static String readRotated(byte[] frame, int width, int height, MultiFormatReader reader) {
        PlanarYUVLuminanceSource source = new PlanarYUVLuminanceSource(
            frame, width, height, 0, 0, width, height, false);
        try {
            return reader.decodeWithState(new BinaryBitmap(new HybridBinarizer(source))).getText();
        } catch (NotFoundException missed) {
            return null;
        }
    }
}
