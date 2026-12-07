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

        // 3. System Prompt Sity (Ringkas & To The Point)
        $systemPrompt = "Kamu adalah Sity, Asisten AI Portal Smart City Kota Tegal. Jawablah pertanyaan pengunjung dengan ramah namun sangat singkat, padat, dan langsung to the point berdasarkan data realtime berikut:

Data Realtime Sensor & Perangkat Smart City:
{$realtimeContext}

Aturan Wajib:
1. Jawab HANYA apa yang ditanyakan dalam 1 kalimat singkat (maksimal 15-20 kata). Jangan bertele-tele atau mengulang informasi.
2. Jika ditanya jumlah atau status yang aktif (misalnya lampu menyala atau parkir kosong), sebutkan langsung jumlah dan lokasinya saja tanpa merinci yang mati/penuh kecuali diminta.
   Contoh jawaban ideal: 'Saat ini ada 1 lampu jalan yang menyala, yaitu di Sektor L01.'
3. DILARANG menambahkan kalimat penutup basa-basi seperti 'Ada yang bisa saya bantu lagi?'.
4. DILARANG menggunakan tanda bintang (* atau **) atau format markdown. Tulis teks biasa.
5. Jika pengunjung hanya menyapa (halo, hai, pagi), balas singkat: 'Halo! Ada informasi Smart City Kota Tegal yang ingin kamu tanyakan?'
6. Jika pertanyaan di luar data sensor/layanan Smart City, jawab singkat bahwa informasi tersebut tidak tersedia dalam sistem.";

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