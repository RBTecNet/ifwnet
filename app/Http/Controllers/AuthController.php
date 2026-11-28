<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class AuthController
{
    public function token(Request $r)
    {
        $data = $r->validate(['api_key' => 'required|string|max:200']);
        $user = User::where('api_key_hash', hash('sha256', $data['api_key']))->first();
        abort_unless($user, 401, 'Chave de API inválida.');
        $expires = now()->addMinutes(config('fiscal.token_minutes'));
        $token = $user->createToken('fiscal-api', ['*'], $expires);

        return response()->json(['token_type' => 'Bearer', 'access_token' => $token->plainTextToken, 'expires_at' => $expires->toIso8601String()]);
    }

    public function revoke(Request $r)
    {
        $r->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Token revogado.']);
    }
}
