<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    private function format($user): array
    {
        return [
            'user_id' => $user->user_id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => trim($user->first_name . ' ' . $user->last_name),
            'email' => $user->email,
            'role' => $user->role,
        ];
    }

    public function show(Request $request)
    {
        return response()->json(['data' => $this->format($request->user())]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();

        $attributes = [
            'first_name' => trim($validated['first_name']),
            'last_name' => trim($validated['last_name']),
        ];

        if (Schema::hasColumn('users', 'name')) {
            $attributes['name'] = trim($attributes['first_name'] . ' ' . $attributes['last_name']);
        }

        $user->forceFill($attributes)->save();

        return response()->json(['data' => $this->format($user->fresh())]);
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Current password is incorrect.'],
            ]);
        }

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        $currentTokenId = $request->user()->currentAccessToken()->id;
        $user->tokens()->where('id', '!=', $currentTokenId)->delete();

        return response()->json(['message' => 'Password updated successfully.']);
    }
}