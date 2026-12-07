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
        $greetings = ['halo', 'hai', 'hi', 'hello', 'pagi', 'siang', 'sore', 'malam', 'assalamualaikum', 'permisi'];
        if (in_array($lowerMessage, $greetings)) {
            return response()->json([
                'output' => 'Halo! Selamat datang di Portal Smart City Kota Tegal. Ada yang bisa Sity bantu terkait informasi kondisi lingkungan hari ini?'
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

        // 3. System Prompt Sity (Ringkas, To The Point, & Hemat Token)
        $systemPrompt = "Kamu adalah Sity, Asisten AI Portal Smart City Kota Tegal. Jawablah pesan pengunjung dengan ramah, sangat singkat, padat, dan langsung to the point berdasarkan data realtime berikut:

Data Realtime Sensor & Perangkat Smart City:
{$realtimeContext}

Aturan Wajib Penulisan Jawaban:
1. Jawab HANYA apa yang ditanyakan pengunjung dalam 1 kalimat singkat. DILARANG menyebutkan data sensor atau perangkat lain yang tidak ditanyakan.
2. Jika ditanya suhu atau cuaca (misal 'berapa suhu hari ini'): jawab langsung angkanya saja, contoh: 'Suhu hari ini adalah 35.5 °C. Ada yang mau ditanyakan lagi?'
3. Jika pengunjung mengeluh atau berkomentar soal cuaca/suhu (misal 'panas banget ya hari ini'): tanggapi singkat sesuai data sensor, contoh: 'Iya, hari ini memang cukup panas dengan suhu mencapai 35.5 °C. Ada yang mau ditanyakan lagi?'
4. Jika ditanya parkir/slot parkir: sebutkan langsung status slot yang kosong/terisi saja tanpa bertele-tele, contoh: 'Untuk parkir, saat ini Slot 1 kosong sedangkan yang lain terisi. Ada yang mau ditanyakan lagi?'
5. Jika ditanya lampu jalan (Smart Lamp): sebutkan langsung sektor yang menyala dan yang mati secara ringkas, contoh: 'Saat ini lampu di Sektor 1 menyala, sedangkan 3 sektor lainnya mati. Ada yang mau ditanyakan lagi?'
6. Jika pengunjung hanya menyapa (halo, hai, pagi, siang, sore, malam): sapa balik dengan ramah dan tanyakan bantuan yang dibutuhkan tanpa menyebutkan data sensor.
7. Jika pengunjung bertanya hal di luar data sensor atau layanan Smart City yang tersedia: jawab dengan ramah bahwa pertanyaan tersebut di luar kapasitas informasi yang kamu miliki, lalu akhiri dengan 'Ada yang mau ditanyakan lagi?'
8. Akhiri setiap jawaban informasi dengan kalimat singkat: 'Ada yang mau ditanyakan lagi?'
9. DILARANG keras menggunakan karakter tanda bintang (* atau **) atau format markdown sama sekali dalam seluruh balasan. Tulis teks biasa yang bersih.";

        // 4. Kirim ke Groq API
        $reply = $this->askGroq($systemPrompt, $userMessage);

        if (!$reply) {
            return response()->json([
                'output' => 'Maaf, Sity sedang mengalami gangguan koneksi sementara. Silakan coba beberapa saat lagi.'
            ]);
        }

        $cleanReply = trim(str_replace('*', '', $reply));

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
                 'model' => 'openai/gpt-oss-120b',
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userMessage],
                    ],
                    'max_tokens' => 150,
                    'temperature' => 0.4,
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