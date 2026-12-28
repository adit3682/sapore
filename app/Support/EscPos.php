<?php

namespace App\Support;

/** Pembangun perintah ESC/POS (printer thermal). Hanya ASCII; karakter lain disederhanakan. Menyimpan juga pratinjau teks. */
final class EscPos
{
    private string $buf = '';
    private string $plain = '';

    public function __construct(private readonly int $width = 48)
    {
    }

    public static function widthFor(int $paper): int
    {
        return $paper === 58 ? 32 : 48;
    }

    public static function ascii(string $s): string
    {
        $s = strtr($s, [
            'É' => 'E', 'é' => 'e', 'è' => 'e', 'È' => 'E', 'à' => 'a', 'ü' => 'u', 'ö' => 'o',
            '×' => 'x', '·' => '-', '—' => '-', '–' => '-', '’' => "'", '“' => '"', '”' => '"', '•' => '*',
        ]);

        return preg_replace('/[^\x20-\x7E]/u', '?', $s) ?? preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    public function width(): int
    {
        return $this->width;
    }

    public function init(): self
    {
        $this->buf .= "\x1B\x40";

        return $this;
    }

    public function align(string $a): self
    {
        $this->buf .= "\x1B\x61".chr(['left' => 0, 'center' => 1, 'right' => 2][$a] ?? 0);

        return $this;
    }

    public function bold(bool $on): self
    {
        $this->buf .= "\x1B\x45".chr($on ? 1 : 0);

        return $this;
    }

    /** Lebar x tinggi 1..2 (mis. size(1, 2) = tinggi dua kali). */
    public function size(int $w, int $h): self
    {
        $this->buf .= "\x1D\x21".chr(((max(1, min(2, $w)) - 1) << 4) | (max(1, min(2, $h)) - 1));

        return $this;
    }

    public function line(string $text = ''): self
    {
        $a = self::ascii($text);
        $this->buf .= $a."\n";
        $this->plain .= $a."\n";

        return $this;
    }

    /** Pecah teks panjang menjadi beberapa baris selebar kertas. */
    public function wrap(string $text, string $indent = ''): self
    {
        $room = max(8, $this->width - strlen($indent));
        $rest = trim(self::ascii($text));
        if ($rest === '') {
            return $this->line($indent);
        }
        foreach (explode("\n", wordwrap($rest, $room, "\n", true)) as $part) {
            $this->line($indent.$part);
        }

        return $this;
    }

    public function rule(string $ch = '-'): self
    {
        return $this->line(str_repeat($ch, $this->width));
    }

    /** Kiri dan kanan dalam satu baris. */
    public function lr(string $left, string $right): self
    {
        $left = self::ascii($left);
        $right = self::ascii($right);
        $room = $this->width - strlen($right) - 1;
        if (strlen($left) > $room) {
            $left = substr($left, 0, max(0, $room));
        }

        return $this->line(str_pad($left, $this->width - strlen($right)).$right);
    }

    public function feed(int $n = 3): self
    {
        $this->buf .= "\x1B\x64".chr($n);

        return $this;
    }

    public function cut(): self
    {
        $this->buf .= "\x1D\x56\x42\x00"; // potong parsial

        return $this;
    }

    public function bytes(): string
    {
        return $this->buf;
    }

    public function plain(): string
    {
        return $this->plain;
    }

    /** Teks biasa (mis. struk/rekap) menjadi perintah printer; baris yang diawali TOTAL dicetak tebal. */
    public static function fromText(string $text, int $width = 48): self
    {
        $e = (new self($width))->init();
        foreach (explode("\n", $text) as $line) {
            $trimmed = ltrim($line);
            $bold = str_starts_with($trimmed, 'TOTAL')
                || str_starts_with($trimmed, 'Total bersih')
                || str_starts_with($trimmed, 'VOID ');
            $e->bold($bold)->line($line)->bold(false);
        }

        return $e->feed(3)->cut();
    }
}
