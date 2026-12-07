<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class MitraController extends Controller
{
    public function eligibility()
    {
        $user = auth()->user();

        return response()->json([
            'success' => true,
            'data' => [
                'is_seller' => (int) $user->role_id === 1,
                'eligible' => $this->isEligible($user),
                'requirements' => $this->requirements($user),
            ],
        ], 200);
    }

    public function join(Request $request)
    {
        $request->validate([
            'agree_terms' => 'accepted',
        ], [
            'agree_terms.accepted' => 'You must agree to the partner terms and conditions.',
        ]);

        $user = auth()->user();

        if ((int) $user->role_id === 1) {
            return response()->json([
                'success' => false,
                'message' => 'You are already a partner.',
            ], 400);
        }

        if (!$this->isEligible($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Partner requirements are not met.',
                'data' => ['requirements' => $this->requirements($user)],
            ], 422);
        }

        $user->update(['role_id' => 1]);

        return response()->json([
            'success' => true,
            'message' => 'You are now a partner.',
        ], 200);
    }

    private function requirements(User $user): array
    {
        return [
            ['key' => 'email', 'label' => 'Email terdaftar', 'met' => (bool) $user->email],
            ['key' => 'verified', 'label' => 'Email terverifikasi', 'met' => (bool) $user->email_verified_at],
            ['key' => 'password', 'label' => 'Password sudah diatur', 'met' => (bool) $user->password],
            ['key' => 'phone', 'label' => 'Nomor telepon diisi', 'met' => (bool) $user->phone],
        ];
    }

    private function isEligible(User $user): bool
    {
        return collect($this->requirements($user))->every(fn (array $item) => $item['met']);
    }
}
