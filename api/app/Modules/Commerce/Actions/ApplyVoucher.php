<?php

namespace App\Modules\Commerce\Actions;

use App\Modules\Commerce\Enums\OrderStatus;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Voucher;
use App\Support\ApiException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Validasi voucher (PAY-02): aktif, masa berlaku, kuota, minimal transaksi, 1x per user.
 *
 * Kuota dan aturan 1x per user menghitung order lunas DAN order yang sedang menunggu
 * pembayaran (instruksi bayar sudah dibuat, reservasi belum habis). Aturan dicek saat voucher
 * dipasang, lalu dicek ulang dengan kunci baris voucher sebelum instruksi bayar dibuat
 * (lihat ChargeOrder), karena setelah itu learner sudah bisa membayar harga diskon.
 */
class ApplyVoucher
{
    public function handle(Order $order, string $code): Order
    {
        $this->ensureEditable($order);

        $voucher = Voucher::whereRaw('upper(code) = ?', [strtoupper(trim($code))])->first();

        if (! $voucher) {
            $this->fail('Kode voucher tidak ditemukan.');
        }

        $this->ensureUsable($voucher, $order);

        $discount = $voucher->discountFor($order->subtotal);

        $order->update([
            'voucher_id' => $voucher->id,
            'discount' => $discount,
            'total' => $order->subtotal - $discount,
        ]);

        return $order;
    }

    /**
     * Cek ulang voucher yang terpasang tepat sebelum instruksi bayar dibuat.
     * Harus dipanggil di dalam transaksi: baris voucher dikunci sampai transaksi selesai,
     * sehingga checkout lain dengan voucher yang sama menunggu dan ikut menghitung order ini.
     */
    public function revalidate(Order $order): void
    {
        if ($order->voucher_id === null) {
            return;
        }

        $voucher = Voucher::whereKey($order->voucher_id)->lockForUpdate()->first();

        if (! $voucher) {
            $this->fail('Kode voucher tidak ditemukan.');
        }

        $this->ensureUsable($voucher, $order);
    }

    public function remove(Order $order): Order
    {
        $this->ensureEditable($order);

        $order->update(['voucher_id' => null, 'discount' => 0, 'total' => $order->subtotal]);

        return $order;
    }

    private function ensureUsable(Voucher $voucher, Order $order): void
    {
        if (! $voucher->is_active) {
            $this->fail('Kode voucher tidak ditemukan.');
        }
        if (($voucher->starts_at && $voucher->starts_at->isFuture()) || ($voucher->ends_at && $voucher->ends_at->isPast())) {
            $this->fail('Voucher sudah tidak berlaku.');
        }
        if ($order->subtotal < $voucher->min_subtotal) {
            $this->fail('Total belanja belum memenuhi minimal transaksi voucher.');
        }

        $otherOrders = $this->ordersHoldingVoucher($voucher, $order);

        if ($voucher->quota !== null && $voucher->used_count + (clone $otherOrders)->where('status', OrderStatus::Pending)->count() >= $voucher->quota) {
            $this->fail('Kuota voucher sudah habis.');
        }
        if ((clone $otherOrders)->where('user_id', $order->user_id)->exists()) {
            $this->fail('Voucher ini sudah pernah kamu pakai.');
        }
    }

    /**
     * Order lain yang memakai voucher: sudah lunas, atau menunggu pembayaran dengan reservasi aktif.
     * Order lunas sudah tercatat di used_count; order pending belum.
     *
     * @return Builder<Order>
     */
    private function ordersHoldingVoucher(Voucher $voucher, Order $order): Builder
    {
        return Order::where('voucher_id', $voucher->id)
            ->whereKeyNot($order->id)
            ->where(fn (Builder $query) => $query
                ->where('status', OrderStatus::Paid)
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('status', OrderStatus::Pending)
                    ->whereNotNull('payment_instruction')
                    ->where('reserved_until', '>', now())));
    }

    private function fail(string $message): never
    {
        throw new ApiException($message, 'voucher_invalid', 422, ['code' => [$message]]);
    }

    private function ensureEditable(Order $order): void
    {
        if (! $order->isPending() || $order->payment_instruction !== null) {
            throw new ApiException('Voucher tidak bisa diubah setelah instruksi bayar dibuat.', 'order_locked', 409);
        }
    }
}
