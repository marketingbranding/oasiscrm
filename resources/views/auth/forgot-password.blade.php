<x-guest-layout>
    <div class="mb-4 border-b-2 border-black pb-4">
        <h1 class="font-[Helvetica] text-3xl font-black uppercase">Lupa kata sandi</h1>
        <p class="mt-2 text-sm text-gray-700">Masukkan email akun Anda. Kami akan mengirim tautan reset kata sandi yang berlaku 60 menit.</p>
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}">
        @csrf

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>
                Kirim tautan reset
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
