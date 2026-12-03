<?php

namespace Database\Factories;

use App\Models\Paper;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\PaperFullText>
 */
class PaperFullTextFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = 'Metode penelitian memakai survei daring terhadap 120 mahasiswa. '
            .'Hasil menunjukkan akurasi meningkat 12 persen setelah intervensi. '
            .'Keterbatasan penelitian ini adalah sampel hanya dari satu universitas. '
            .str_repeat('Teks full text tambahan untuk pengujian. ', 40);

        return [
            'paper_id' => Paper::factory(),
            'source' => 'provider',
            'source_url' => 'https://example.org/papers/sample.pdf',
            'status' => 'ready',
            'text' => $text,
            'text_chars' => mb_strlen($text),
            'error_message' => null,
        ];
    }
}
