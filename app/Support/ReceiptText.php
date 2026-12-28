<?php

namespace App\Support;

/** Struk (array dari ReceiptService) menjadi teks monospace selebar kertas. Setara dengan formatReceipt di aplikasi kasir. */
final class ReceiptText
{
    public static function format(array $d): string
    {
        $w = ((int) ($d['paper'] ?? 80)) === 58 ? 32 : 48;
        $e = new EscPos($w);
        $money = fn ($v) => number_format((float) $v, 0, ',', '.');
        $rate = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
        $center = function (string $t) use ($e, $w) {
            foreach (explode("\n", wordwrap(EscPos::ascii($t), $w, "\n", true)) as $part) {
                $e->line(strlen($part) >= $w ? $part : rtrim(str_pad($part, $w, ' ', STR_PAD_BOTH)));
            }
        };
        $isReturn = ($d['kind'] ?? '') === 'return';

        foreach (['business', 'branch', 'address', 'phone'] as $k) {
            if (! empty($d[$k])) {
                $center((string) $d[$k]);
            }
        }
        $e->rule();
        $e->lr($isReturn ? 'Retur' : 'No', (string) $d['number']);
        if ($isReturn && ! empty($d['order_number'])) {
            $e->lr('Order', (string) $d['order_number']);
        }
        $e->lr('Tanggal', (string) $d['date']);
        foreach (['cashier' => 'Kasir', 'customer_name' => 'Pemesan', 'table' => 'Meja', 'order_type' => 'Tipe'] as $k => $label) {
            if (! empty($d[$k])) {
                $e->lr($label, (string) $d[$k]);
            }
        }
        $e->rule();

        foreach ($d['lines'] ?? [] as $l) {
            $e->wrap((string) $l['name']);
            $e->lr('  '.$l['qty'].' x '.$money($l['unit_price']), $money($l['line_total']));
        }
        $e->rule();

        $e->lr('Subtotal', $money($d['subtotal']));
        if ($isReturn) {
            $e->lr('Pajak', $money($d['tax']));
            $e->lr('Service', $money($d['service']));
        } else {
            if (isset($d['tax'])) {
                $e->lr('Pajak ('.$rate($d['tax_rate']).'%)', $money($d['tax']));
            }
            if (isset($d['service'])) {
                $e->lr('Service ('.$rate($d['service_rate']).'%)', $money($d['service']));
            }
        }
        $e->lr('TOTAL', $money($d['total']));
        $e->rule();

        if ($isReturn) {
            $e->lr('Dana kembali via', (string) $d['refund_method']);
            $e->lr('Barang', (string) $d['mode']);
            $e->wrap('Alasan: '.$d['reason']);
        } else {
            $e->lr('Bayar ('.$d['payment_method'].')', $money($d['amount_paid']));
            if (($d['payment_method'] ?? '') === 'Tunai') {
                $e->lr('Kembali', $money($d['change']));
            }
            if ((float) ($d['refunded_total'] ?? 0) > 0) {
                $e->rule();
                foreach ($d['returns'] ?? [] as $r) {
                    $e->lr('Retur '.$r['number'], '-'.$money($r['total']));
                }
                $e->lr('Total bersih', $money($d['net_total']));
            }
        }
        $e->rule();
        $center((string) ($d['footer'] ?? ''));

        return rtrim($e->plain(), "\n");
    }
}
