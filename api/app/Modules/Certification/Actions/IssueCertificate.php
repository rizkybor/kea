<?php

namespace App\Modules\Certification\Actions;

use App\Modules\Certification\Models\Certificate;
use App\Modules\Learning\Enums\SubmissionStatus;
use App\Modules\Learning\Models\Enrollment;

class IssueCertificate
{
    public function handle(Enrollment $enrollment): Certificate
    {
        $enrollment->loadMissing('user', 'program', 'cohort');

        $finalScore = $enrollment->submissions()->where('status', SubmissionStatus::Reviewed)->avg('score');

        return Certificate::firstOrCreate(
            ['enrollment_id' => $enrollment->id],
            [
                'code' => $this->code($enrollment),
                'recipient_name' => $enrollment->user->name,
                'program_title' => $enrollment->program->title,
                'cohort_name' => $enrollment->cohort?->name,
                'final_score' => $finalScore !== null ? (int) round($finalScore) : null,
                'issued_at' => now(),
            ],
        );
    }

    /**
     * Huruf/angka yang tidak mudah tertukar saat diketik ulang (tanpa 0/O, 1/I/L).
     */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const RANDOM_LENGTH = 8;

    /**
     * Format: KEA-{KODE PROGRAM}-{TAHUN}-{8 KARAKTER ACAK}, mis. KEA-FSWD-2026-7KQ4M2XA.
     * Bagian acak (31^8 kemungkinan) mencegah kode ditebak berurutan untuk mengambil data alumni
     * lewat halaman verifikasi publik.
     */
    private function code(Enrollment $enrollment): string
    {
        $prefix = sprintf('KEA-%s-%s-', strtoupper($enrollment->program->code), now()->format('Y'));

        do {
            $code = $prefix.$this->randomPart();
        } while (Certificate::where('code', $code)->exists());

        return $code;
    }

    private function randomPart(): string
    {
        $lastIndex = strlen(self::CODE_ALPHABET) - 1;
        $characters = '';

        for ($i = 0; $i < self::RANDOM_LENGTH; $i++) {
            $characters .= self::CODE_ALPHABET[random_int(0, $lastIndex)];
        }

        return $characters;
    }
}
