<?php

namespace App\Support;

/**
 * Angka -> kata-kata bahasa Indonesia untuk baris "Terbilang" pada formulir.
 * Contoh: 1461500 -> "Satu juta empat ratus enam puluh satu ribu lima ratus rupiah".
 * Sen (bila ada) ditulis "... rupiah dua puluh lima sen".
 */
class Terbilang
{
    private const WORDS = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

    public static function rupiah($value): string
    {
        $value = round(abs((float) $value), 2);
        $whole = (int) floor($value);
        $cents = (int) round(($value - $whole) * 100);

        $text = ($whole === 0 ? 'nol' : self::words($whole)).' rupiah';
        if ($cents > 0) {
            $text .= ' '.self::words($cents).' sen';
        }

        return ucfirst(trim(preg_replace('/\s+/', ' ', $text)));
    }

    public static function words(int $n): string
    {
        if ($n < 12) {
            return self::WORDS[$n];
        }
        if ($n < 20) {
            return self::words($n - 10).' belas';
        }
        if ($n < 100) {
            return self::words(intdiv($n, 10)).' puluh '.self::words($n % 10);
        }
        if ($n < 200) {
            return 'seratus '.self::words($n - 100);
        }
        if ($n < 1000) {
            return self::words(intdiv($n, 100)).' ratus '.self::words($n % 100);
        }
        if ($n < 2000) {
            return 'seribu '.self::words($n - 1000);
        }
        if ($n < 1000000) {
            return self::words(intdiv($n, 1000)).' ribu '.self::words($n % 1000);
        }
        if ($n < 1000000000) {
            return self::words(intdiv($n, 1000000)).' juta '.self::words($n % 1000000);
        }
        if ($n < 1000000000000) {
            return self::words(intdiv($n, 1000000000)).' miliar '.self::words($n % 1000000000);
        }

        return self::words(intdiv($n, 1000000000000)).' triliun '.self::words($n % 1000000000000);
    }
}
