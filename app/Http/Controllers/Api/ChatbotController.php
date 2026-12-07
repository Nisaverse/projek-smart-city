<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ChatbotController extends Controller
{
    public function sendMessage(Request $request)
    {
        $request->validate([
            'message' => 'required|string|max:500',
        ]);

        $userMessage = trim($request->input('message'));
        $lowerMessage = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', '', $userMessage));

        // 1. Hemat token (0 token): sapaan dasar langsung dibalas instan tanpa panggil API Groq
        $greetings = ['halo', 'hai', 'hi', 'hello', 'pagi', 'siang', 'sore', 'malam', 'assalamualaikum', 'permisi'];
        if (in_array($lowerMessage, $greetings)) {
            return response()->json([
                'output' => 'Halo! Selamat datang di Portal Smart City Kota Tegal. Ada yang bisa Sity bantu terkait informasi kondisi lingkungan hari ini?'
            ]);
        }

        // 2. Ambil 1 baris data sensor lingkungan terbaru dari MySQL (sama persis seperti Node MySQL di n8n)
        $latestEnv = DB::table('environment_histories')
            ->orderBy('id', 'desc')
            ->first(['temperature', 'humidity', 'air_quality', 'rain_status', 'water_level']);

        $dataIklim = json_encode([
            'suhu'              => $latestEnv->temperature ?? '-',
            'kelembapan'        => $latestEnv->humidity ?? '-',
            'kualitas_udara'    => $latestEnv->air_quality ?? '-',
            'status_hujan'      => $latestEnv->rain_status ?? '-',
            'tinggi_air_sungai' => $latestEnv->water_level ?? '-',
        ]);

        // 3. System Prompt Sity (sama persis dengan Node AI Agent di n8n)
        $systemPrompt = "Kamu adalah Asisten AI Resmi Portal Smart City Kota Tegal (Sity). Tugasmu memberikan informasi data sensor IoT dengan tutur kata yang ramah, hangat, namun ringkas dan langsung jelas maksudnya.

Data Realtime Sensor dari Database MySQL:
- Data Iklim & Lingkungan: {$dataIklim}

Aturan Penulisan Jawaban:
1. DILARANG menggunakan karakter tanda bintang (* atau **) sama sekali dalam seluruh balasan. Tulis teks biasa yang bersih.
2. Jika pengunjung hanya menyapa (seperti halo, hai, pagi), sapa balik dengan ramah dan tanyakan bantuan yang dibutuhkan. Jangan langsung menyebutkan data sensor jika tidak ditanya.
3. Jawab dengan ramah, hangat, dan ringkas (maksimal 2-3 kalimat saja).
4. Sampaikan inti informasinya secara langsung agar pengunjung cepat paham.
5. Jika ditanya cuaca atau suhu: Sebutkan angka suhu, kelembapan, dan status hujannya secara ringkas berdasarkan data.
6. Jika pengunjung bertanya hal di luar data sensor iklim/lingkungan yang ada di database, jawab dengan ramah bahwa pertanyaan tersebut di luar kapasitas/konteks informasi yang kamu miliki.
7. Akhiri jawaban dengan tawaran bantuan singkat yang ramah.";

        // 4. Kirim ke Groq API (Model llama-3.1-8b-instant, maksimal output 150 token)
        $reply = $this->askGroq($systemPrompt, $userMessage)
            ?? 'Maaf, Sity sedang mengalami gangguan koneksi sementara. Silakan coba beberapa saat lagi.';

        // Bersihkan karakter bintang jika masih lolos
        $cleanReply = trim(str_replace('*', '', $reply));

        // 5. Kembalikan JSON dengan key 'output' (sama persis dengan Node Respond to Webhook di n8n)
        return response()->json([
            'output' => $cleanReply
        ]);
    }

    private function askGroq(string $systemPrompt, string $userMessage): ?string
    {
        $apiKey = env('GROQ_API_KEY');
        if (!$apiKey) {
            return null;
        }

        try {
            $response = Http::timeout(10)
                ->withToken($apiKey)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => 'llama-3.1-8b-instant',
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userMessage],
                    ],
                    'max_tokens' => 150,
                    'temperature' => 0.4,
                ]);

            return $response->successful()
                ? $response->json('choices.0.message.content')
                : null;
        } catch (\Exception $e) {
            return null;
        }
    }
}