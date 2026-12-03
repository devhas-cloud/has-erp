<?php

namespace Tests\Unit;

use App\Support\Terbilang;
use PHPUnit\Framework\TestCase;

class TerbilangTest extends TestCase
{
    public function test_rupiah_words(): void
    {
        $this->assertSame('Satu juta empat ratus enam puluh satu ribu lima ratus rupiah', Terbilang::rupiah(1461500));
        $this->assertSame('Nol rupiah', Terbilang::rupiah(0));
        $this->assertSame('Sebelas rupiah', Terbilang::rupiah(11));
        $this->assertSame('Seratus sembilan belas rupiah', Terbilang::rupiah(119));
        $this->assertSame('Seribu rupiah', Terbilang::rupiah(1000));
        $this->assertSame('Dua ribu dua puluh enam rupiah', Terbilang::rupiah(2026));
        $this->assertSame('Seratus ribu rupiah', Terbilang::rupiah(100000));
        $this->assertSame('Satu miliar dua ratus lima puluh juta rupiah', Terbilang::rupiah(1250000000));
        $this->assertSame('Sepuluh ribu lima ratus rupiah dua puluh lima sen', Terbilang::rupiah(10500.25));
    }
}
