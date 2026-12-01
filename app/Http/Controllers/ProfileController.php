<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Profil akun yang sedang login. Semua aksi selalu mengenai Auth::user() —
 * tidak ada parameter id — sehingga user tidak bisa mengubah akun lain.
 * Username, role, divisi & hak akses tetap dikelola Admin lewat User Management.
 */
class ProfileController extends Controller
{
    public function edit()
    {
        $user = Auth::user()->load(['division', 'hierarchyRole']);

        return view('profile.edit', compact('user'));
    }

    public function update(Request $request): RedirectResponse
    {
        $user = Auth::user();

        $validated = $request->validate([
            'full_name' => 'required|string|max:150',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'phone_number' => 'nullable|string|max:20',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ], [
            'photo.image' => 'The photo must be an image.',
            'photo.mimes' => 'The photo must be JPG, PNG or WEBP.',
            'photo.max' => 'Maximum photo size is 2 MB.',
        ]);

        $data = [
            'full_name' => $validated['full_name'],
            'email' => $validated['email'],
            'phone_number' => $validated['phone_number'] ?? null,
        ];

        if ($request->hasFile('photo')) {
            $this->deleteStoredPhoto($user->icon);
            $data['icon'] = $request->file('photo')->store('avatars', 'public');
        }

        $user->update($data);

        return redirect()->route('profile.edit')
            ->with('success', 'Profile updated.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('password', [
            'current_password' => 'required|current_password',
            'password' => 'required|string|min:6|confirmed|different:current_password',
        ], [
            'current_password.current_password' => 'The current password is incorrect.',
            'password.confirmed' => 'The password confirmation does not match.',
            'password.different' => 'The new password must be different from the current password.',
        ]);

        Auth::user()->update(['password' => $validated['password']]);

        return redirect()->route('profile.edit')
            ->with('success', 'Password changed.');
    }

    public function destroyPhoto(): RedirectResponse
    {
        $user = Auth::user();

        $this->deleteStoredPhoto($user->icon);
        $user->update(['icon' => null]);

        return redirect()->route('profile.edit')
            ->with('success', 'Profile photo removed.');
    }

    /**
     * Hanya hapus file yang memang kita simpan di disk public (path relatif).
     * Nilai icon berupa URL eksternal dibiarkan.
     */
    private function deleteStoredPhoto(?string $icon): void
    {
        if ($icon && ! preg_match('#^(https?:)?/#i', $icon)) {
            Storage::disk('public')->delete($icon);
        }
    }
}
