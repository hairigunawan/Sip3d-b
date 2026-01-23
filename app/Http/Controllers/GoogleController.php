<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

class GoogleController extends Controller
{
    /**
     * Redirect ke Google (simpan intent role di session bila ada)
     * Contoh URL:
     * /auth/google/redirect/admin
     * /auth/google/redirect/dosen
     */
    public function redirect(Request $request, $role = null)
    {
        if ($role) {
            $request->session()->put('login_intent', $role);
        } else {
            $request->session()->forget('login_intent');
        }

        return Socialite::driver('google')
            ->redirect();
    }

    /**
     * Callback dari Google
     */
    public function callback(Request $request)
    {
        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (\Exception $e) {
            return redirect()->route('login.pilih')
                ->withErrors(['google' => 'Gagal login dengan Google.']);
        }

        // Ambil intent login
        $intent = $request->session()->pull('login_intent');

        // Cari user berdasarkan email
        $user = User::where('email', $googleUser->getEmail())->first();

        /**
         * =========================================
         * JIKA USER SUDAH ADA
         * =========================================
         */
        if ($user) {
            // Update Google ID & Avatar jika belum ada atau berubah
            $user->update([
                'google_id' => $googleUser->getId(),
                'avatar'    => $googleUser->getAvatar(),
            ]);

            // CHECK ROLE UPDATE FOR GMAIL
            if (str_ends_with($user->email, '@gmail.com') && $user->email !== 'admin@gmail.com') {
                if ($user->role !== 'admin' && $user->role !== 'dosen') {
                    $user->update(['role' => 'dosen']);
                    session()->flash('success', 'Role akun Anda telah diperbarui menjadi Dosen karena menggunakan Gmail.');
                }
            }

            // Jika ada intent dan tidak sama dengan role user
            if ($intent && $user->role !== $intent) {
                // Jangan blokir, tapi arahkan ke role yang benar dengan pesan peringatan
                session()->flash('warning', "Anda terdaftar sebagai <b>" . ucfirst($user->role) . "</b>, bukan " . ucfirst($intent) . ". Login berhasil sebagai " . ucfirst($user->role) . ".");
            }

            // Login User
            Auth::login($user);

            // Sync Profile
            $this->syncProfileData($user, $user->role);

            session(['active_role' => $user->role]);

            return $this->redirectByActiveRole();
        }

        /**
         * =========================================
         * JIKA USER BARU
         * =========================================
         */
        // KEAMANAN: Hapus logika $intent ?? 'mahasiswa'
        // Logika Baru: Gmail (non-admin) -> Dosen, Lainnya -> Mahasiswa
        $email = $googleUser->getEmail();
        $roleToAssign = 'mahasiswa';

        if (str_ends_with($email, '@gmail.com') && $email !== 'admin@gmail.com') {
             $roleToAssign = 'dosen';
        }

        // Jika user mencoba login lewat form admin/dosen, beri peringatan jika role yg didapat beda
        if ($intent && $intent !== $roleToAssign) {
            session()->flash('warning', 'Akun baru otomatis ditetapkan sebagai <b>' . ucfirst($roleToAssign) . '</b>.');
        }

        $user = User::create([
            'name'     => $googleUser->getName(),
            'email'    => $googleUser->getEmail(),
            'password' => bcrypt(\Illuminate\Support\Str::random(24)),
            'role'     => $roleToAssign,
        ]);

        Auth::login($user);

        // Sync Profile
        $this->syncProfileData($user, $user->role);

        session(['active_role' => $user->role]);

        return $this->redirectByActiveRole();
    }

    /**
     * Halaman konfirmasi role
     */
    public function confirmRole(Request $request)
    {
        $currentRole = $request->session()->get('current_role');
        $intent = $request->session()->get('intent_role');

        if (!$currentRole || !$intent) {
            return redirect()->route('login.pilih');
        }

        return view('auth.confirm_role', compact('currentRole', 'intent'));
    }

    /**
     * Lanjutkan setelah user memilih role
     */
    public function confirmRoleContinue(Request $request)
    {
        $temp = $request->session()->get('google_temp_user');
        $currentRole = $request->session()->get('current_role');
        $intent = $request->session()->get('intent_role');

        if (!$temp || !isset($temp['email'])) {
            return redirect()->route('login.pilih')
                ->withErrors(['google' => 'Sesi login tidak valid.']);
        }

        $user = User::where('email', $temp['email'])->first();
        if (!$user) {
            return redirect()->route('login.pilih')
                ->withErrors(['google' => 'Akun tidak ditemukan.']);
        }

        Auth::login($user);

        // BLOCKER: Tidak boleh ganti role via Login Google
        // User minta: "kan gaboleh klo ga dari admin"
        // Jadi opsi 'intent' untuk update role DIHAPUS.

        // Jika user memaksa pilih intent (misal via inspect element), abaikan dan tetap pakai current role
        // Atau return error.

        $finalRole = $currentRole ?? $user->role;

        // Sync Profile untuk role saat ini
        $this->syncProfileData($user, $finalRole);

        session(['active_role' => $finalRole]);

        // Bersihkan session sementara
        $request->session()->forget([
            'google_temp_user',
            'current_role',
            'intent_role',
            'login_intent',
        ]);

        return $this->redirectByActiveRole();
    }

    /**
     * Batalkan konfirmasi
     */
    public function confirmRoleCancel(Request $request)
    {
        $request->session()->forget([
            'google_temp_user',
            'current_role',
            'intent_role',
            'login_intent',
        ]);

        return redirect()->route('login.pilih');
    }

    /**
     * =========================================
     * 🔥 HELPER FINAL (ANTI SALAH ROLE)
     * =========================================
     */
    protected function redirectByActiveRole()
    {
        $role = session('active_role', Auth::user()->role);

        switch ($role) {
            case 'admin':
                return redirect()->route('admin.dashboard');

            case 'dosen':
                return redirect()->route('dosen.dashboard');

            case 'mahasiswa':
                return redirect()->route('mahasiswa.dashboard');
        }
    }

    /**
     * Pastikan data profile (Dosen/Mahasiswa) ada saat user login/ganti role
     */
    protected function syncProfileData($user, $role)
    {
        if ($role === 'dosen') {
            \App\Models\Dosen::firstOrCreate(
                ['email' => $user->email],
                [
                    'nama' => $user->name,
                    'nidn' => '-', // Dummy, user harus update profil nanti
                    'jabatan' => '-',
                    'fakultas' => '-',
                    'prodi' => '-',
                    'tahun' => date('Y'),
                    'status' => 'Aktif',
                ]
            );
        } elseif ($role === 'mahasiswa') {
            // Cek apakah tabel mahasiswas punya user_id (tergantung migrasi)
            // Di Seeder tadi ada user_id, tapi di model Mahasiswa juga ada user_id.
            // Kita pakai email sebagai kunci aman jika user_id nullable/tidak konsisten.

            // Cek struktur tabel mahasiswa dari seeder: punya user_id & email.
            // AUTOMATIC NIM & ANGKATAN EXTRACTION
            $nim = '-';
            $angkatan = date('Y');

            $emailLower = strtolower(trim($user->email));
            $domain = '@mhs.politala.ac.id';

            // 1. Cek dari Email
            if (str_ends_with($emailLower, $domain)) {
                $parts = explode('@', $emailLower);
                $nimCandidate = $parts[0];
                if (is_numeric($nimCandidate)) {
                    $nim = $nimCandidate;
                }
            }

            // 2. Jika gagal dari email, Cek dari Nama (regex cari angka 8-15 digit)
            // Contoh: "2401301125 HAIRI GUNAWAN"
            if ($nim === '-') {
                if (preg_match('/\b(\d{8,15})\b/', $user->name, $matches)) {
                    $nim = $matches[1];
                }
            }

            // 3. Update Angkatan based on found NIM
            if ($nim !== '-' && strlen($nim) >= 2) {
                $prefix = substr($nim, 0, 2);
                // Validasi simple: tahun masuk akal (misal 15-99 -> 2015-2099)
                if (is_numeric($prefix) && (int)$prefix > 10) {
                    $angkatan = '20' . $prefix;
                }
            }

            // 4. FALLBACK FINAL: Jika masih '-', generate random unik agar tidak error SQL (Unique Constraint)
            if ($nim === '-') {
                $nim = 'TMP-' . time() . '-' . rand(100, 999);
            }

            $data = [
                'nama' => $user->name,
                'email' => $user->email,
                'nim' => $nim,
                'fakultas' => '-',
                'prodi' => '-',
                'angkatan' => $angkatan,
                'status' => 'Aktif',
            ];

            $data['user_id'] = $user->id;

            // Logika baru: Cek dulu datanya
            $mhs = \App\Models\Mahasiswa::where('email', $user->email)->first();

            if ($mhs) {
                // Jika mahasiswa sudah ada, update data
                $updates = [];

                // CRITICAL: Update user_id agar terhubung ke akun baru (jika akun lama dihapus tapi data mhs tertinggal)
                $updates['user_id'] = $user->id;

                if ($nim !== '-') $updates['nim'] = $nim;
                if ($angkatan !== '-') $updates['angkatan'] = $angkatan;

                // Jangan override prodi/fakultas jika sudah ada isinya
                if ($mhs->prodi == '-' && $data['prodi'] != '-') $updates['prodi'] = $data['prodi'];

                if (!empty($updates)) {
                    $mhs->update($updates);
                }
            } else {
                // Jika belum ada, buat baru
                \App\Models\Mahasiswa::create($data);
            }
        }
    }
}
