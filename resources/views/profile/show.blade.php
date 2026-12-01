<x-app-layout>
    <x-slot name="header">
        <h1 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Profile') }}
        </h1>
    </x-slot>

    {{-- EA-4 (F-03): with central sign-in, the password belongs to InfoDot. The password, two-factor, other-sessions and
         deletion forms all ask for a local password that the person has never had, so they are replaced by one place
         that says where each of those is done. --}}
    @php($central = \App\Support\CentralSignIn::active())
    <div>
        <div class="max-w-7xl mx-auto py-10 sm:px-6 lg:px-8">
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-information-form')

                <x-section-border />
            @endif

            @if ($central)
                <div class="mt-10 sm:mt-0">
                    <x-action-section>
                        <x-slot name="title">{{ __('Signing in') }}</x-slot>
                        <x-slot name="description">{{ __('You sign in to Dot.Notify with your InfoDot account.') }}</x-slot>
                        <x-slot name="content">
                            <p class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
                                {{ __('Your password, two-step sign-in and signed-in devices are managed in InfoDot. Changing them there applies here too.') }}
                            </p>
                            <div class="mt-5">
                                <form method="GET" action="{{ rtrim((string) config('ecosystem.platforms.infodot.url', 'https://infodot.co.za'), '/') }}/user/profile">
                                    <x-secondary-button type="submit">{{ __('Open my InfoDot account') }}</x-secondary-button>
                                </form>
                            </div>
                        </x-slot>
                    </x-action-section>
                </div>

                <x-section-border />
            @endif

            @if (! $central && Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-section-border />
            @endif

            @if (! $central && Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-section-border />
            @endif

            @unless ($central)
            <div class="mt-10 sm:mt-0">
                @livewire('profile.logout-other-browser-sessions-form')
            </div>
            @endunless

            {{-- EA-3 (D-04): POPIA s23 access, self-service. --}}
            <x-section-border />

            <div class="mt-10 sm:mt-0">
                <x-action-section>
                    <x-slot name="title">{{ __('Your data') }}</x-slot>
                    <x-slot name="description">{{ __('What Dot.Notify holds about you, in one file.') }}</x-slot>
                    <x-slot name="content">
                        <p class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
                            {{ __('Your profile, your companies and roles, your notification preferences, your in-app notifications, and the messages sent to your address in the companies you belong to (kept 90 days).') }}
                        </p>
                        <div class="mt-5">
                            <form method="GET" action="{{ route('profile.data-export') }}">
                                <x-secondary-button type="submit">{{ __('Download my data') }}</x-secondary-button>
                            </form>
                        </div>
                    </x-slot>
                </x-action-section>
            </div>

            @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures() && ! $central)
                <x-section-border />

                <div class="mt-10 sm:mt-0">
                    @livewire('profile.delete-user-form')
                </div>
            @elseif ($central)
                <x-section-border />

                <div class="mt-10 sm:mt-0">
                    <x-action-section>
                        <x-slot name="title">{{ __('Delete your Dot.Notify account') }}</x-slot>
                        <x-slot name="description">{{ __('Your InfoDot account is not affected.') }}</x-slot>
                        <x-slot name="content">
                            <p class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
                                {{ __('Write to privacy@infodot.co.za from this address and we delete your Dot.Notify account, its preferences and its notifications within 30 days. Download your data first if you want a copy.') }}
                            </p>
                        </x-slot>
                    </x-action-section>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
