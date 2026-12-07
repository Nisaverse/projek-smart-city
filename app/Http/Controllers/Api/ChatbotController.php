<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IoTStateManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    private $stateManager;

    public function __construct(IoTStateManager $stateManager)
    {
        $this->stateManager = $stateManager;
    }

    public function sendMessage(Request $request)
    {
        $request->validate([
            'message' => 'required|string|max:500',
        ]);

        $userMessage = trim($request->input('message'));
        $lowerMessage = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', '', $userMessage));

        // 1. Hemat token (0 token): sapaan dasar langsung dibalas instan
        $greetings = [
            'halo', 'hallo', 'hai', 'hi', 'hy', 'hello',
            'pagi', 'selamat pagi', 'siang', 'selamat siang',
            'sore', 'selamat sore', 'malam', 'selamat malam',
            'assalamualaikum', 'assalamu alaikum', 'permisi', 'p', 'tes', 'test'
        ];

        if (in_array($lowerMessage, $greetings)) {
            return response()->json([
                'output' => 'Halo! Selamat datang di Portal Smart City Kota Tegal. Ada informasi yang bisa Sity bantu?'
            ]);
        }

        // 2. Ambil data REALTIME langsung dari IoTStateManager (sumber yang sama dengan Admin)
        $summary = method_exists($this->stateManager, 'getDashboardSummary')
            ? $this->stateManager->getDashboardSummary()
            : [];

        $envData = method_exists($this->stateManager, 'getEnvironmentData')
            ? $this->stateManager->getEnvironmentData()
            : [];

        $lampData = method_exists($this->stateManager, 'getLampData')
            ? $this->stateManager->getLampData()
            : [];

        $parkingData = method_exists($this->stateManager, 'getParkingData')
            ? $this->stateManager->getParkingData()
            : [];

        // Cadangan dari tabel environment_histories jika ada field yang belum tersedia di stateManager
        $latestHistory = DB::table('environment_histories')->orderBy('id', 'desc')->first();

        $realtimeContext = json_encode([
            'suhu'              => ($envData['temperature'] ?? $summary['temperature'] ?? $latestHistory->temperature ?? '-') . ' °C',
            'kelembapan'        => ($envData['humidity'] ?? $summary['humidity'] ?? $latestHistory->humidity ?? '-') . ' %',
            'kualitas_udara'    => ($envData['air_quality'] ?? $summary['air_quality'] ?? $latestHistory->air_quality ?? '-') . ' AQI',
            'status_hujan'      => $envData['rain_status'] ?? $summary['rain_status'] ?? $latestHistory->rain_status ?? '-',
            'tinggi_air_sungai' => ($envData['water_level'] ?? $summary['water_level'] ?? $latestHistory->water_level ?? '-') . ' cm',
            'smart_lamp'        => $lampData,
            'smart_parking'     => $parkingData,
        ]);

        // 3. System Prompt Sity (Ringkas, To The Point, & Kalimat Selalu Selesai Tuntas)
        $systemPrompt = "Kamu adalah Sity, Asisten AI Portal Smart City Kota Tegal. Jawablah pesan pengunjung dengan ramah, singkat, padat, langsung to the point, dan PASTIKAN setiap kalimat selesai tuntas sampai tanda titik/tanya terakhir.

Data Realtime Sensor & Perangkat Smart City:
{$realtimeContext}

Informasi Umum Kota Tegal:
- Lokasi & Wilayah: Kota pesisir di pantai utara Jawa Tengah, dijuluki Kota Bahari.
- Ikon & Ruang Publik: Alun-Alun Kota Tegal (pusat observatorium iklim mikro & smart city), Balai Kota, Masjid Agung, Taman Pancasila, Stasiun Tegal, dan Water Ledeng.
- Budaya & Kuliner Khas: Menggunakan dialek Jawa Tegal (Ngapak) yang khas, terkenal dengan tradisi teh poci (moci), tahu aci, sate kambing muda, kupat glabed, dan nasi ponggol.

Aturan Wajib Penulisan Jawaban:
1. WAJIB menyelesaikan seluruh kalimat hingga tuntas dengan tanda baca akhir yang jelas. Jangan pernah memutus kalimat di tengah.
2. Jawab HANYA apa yang ditanyakan pengunjung dalam 1-2 kalimat singkat. DILARANG menyebutkan data sensor lain yang tidak ditanyakan.
3. Jika ditanya suhu atau cuaca (misal 'berapa suhu hari ini'): jawab langsung angkanya, contoh: 'Suhu hari ini adalah 35.5 °C. Ada yang mau ditanyakan lagi?'
4. Jika pengunjung mengeluh soal cuaca/suhu (misal 'panas banget ya hari ini'): tanggapi singkat sesuai data suhu, contoh: 'Iya, hari ini memang cukup panas dengan suhu mencapai 35.5 °C. Ada yang mau ditanyakan lagi?'
5. Jika ditanya potensi banjir atau kondisi hujan/air sungai (misal 'klo hujan banjir ga'): jawab berdasarkan data status_hujan dan tinggi_air_sungai (batas waspada biasanya di atas 150 cm), contoh: 'Saat ini status cuaca mendung dengan tinggi air sungai 120 cm sehingga kondisi masih aman dari banjir. Ada yang mau ditanyakan lagi?'
6. Jika ditanya kualitas udara atau apakah udara baik untuk kesehatan (misal 'udara baik ga buat kesehatan'): jawab berdasarkan angka kualitas_udara (0-50 AQI = baik/sehat, 51-100 = sedang, di atas 100 = kurang sehat), contoh: 'Kualitas udara saat ini tercatat 42 AQI dan tergolong baik sehingga aman bagi kesehatan. Ada yang mau ditanyakan lagi?'
7. Jika ditanya parkir/slot parkir: sebutkan langsung status slot yang kosong/terisi saja, contoh: 'Saat ini ada 10 slot parkir yang kosong. Ada yang mau ditanyakan lagi?'
8. Jika ditanya lampu jalan (Smart Lamp): sebutkan langsung sektor yang menyala dan mati secara ringkas, contoh: 'Saat ini lampu di Sektor 1 menyala, sedangkan 3 sektor lainnya mati. Ada yang mau ditanyakan lagi?'
9. Jika ditanya informasi mengenai Kota Tegal (julukan, ikon kota, kuliner khas): jawab akurat dan singkat dalam 1-2 kalimat, lalu akhiri dengan 'Ada yang mau ditanyakan lagi?'
10. Jika pengunjung hanya menyapa (halo, hai, pagi, siang, sore, malam): sapa balik dengan ramah dan tanyakan bantuan yang dibutuhkan tanpa menyebutkan data sensor.
11. Jika pertanyaan benar-benar di luar data sensor, layanan Smart City, dan informasi Kota Tegal: jawab singkat bahwa informasi tersebut tidak tersedia dalam sistem, lalu akhiri dengan 'Ada yang mau ditanyakan lagi?'
12. Akhiri setiap jawaban informasi dengan kalimat singkat: 'Ada yang mau ditanyakan lagi?'
13. DILARANG keras menggunakan karakter tanda bintang (* atau **) atau format markdown sama sekali dalam seluruh balasan. Tulis teks biasa yang bersih.";
       
// 4. Kirim ke Groq API
        $reply = $this->askGroq($systemPrompt, $userMessage);

        if (!$reply) {
            return response()->json([
                'output' => 'Maaf, Sity sedang mengalami gangguan koneksi sementara. Silakan coba beberapa saat lagi.'
            ]);
        }

        $cleanReply = trim(str_replace('*', '', $reply));

        // Hapus blok <think>...</think> jika model Qwen mengeluarkan proses berpikir
$noThinkReply = preg_replace('/<think>.*?<\/think>/s', '', $reply);
$cleanReply = trim(str_replace('*', '', $noThinkReply));

return response()->json([
    'output' => $cleanReply
]);
    }

    private function askGroq(string $systemPrompt, string $userMessage): ?string
    {
        $apiKey = env('GROQ_API_KEY');
        if (!$apiKey) {
            Log::error('Chatbot Error: GROQ_API_KEY tidak terbaca dari .env');
            return null;
        }

        try {
            $response = Http::withoutVerifying()
                ->timeout(15)
                ->withToken($apiKey)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                 'model' => 'qwen/qwen3.8-27b',
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userMessage],
                    ],
                    'max_tokens' => 600,
                    'temperature' => 0.3,
                ]);

            if (!$response->successful()) {
                Log::error('Groq API Gagal (' . $response->status() . '): ' . $response->body());
                return null;
            }

            return $response->json('choices.0.message.content');
        } catch (\Exception $e) {
            Log::error('Groq Exception: ' . $e->getMessage());
            return null;
        }
    }
}