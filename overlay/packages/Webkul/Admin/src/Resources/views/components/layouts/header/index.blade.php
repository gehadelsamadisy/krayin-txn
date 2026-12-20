<header class="sticky top-0 z-[10001] flex items-center justify-between gap-1 border-b border-gray-200 bg-white px-4 py-2.5 transition-all dark:border-gray-800 dark:bg-gray-900">  
    <!-- logo -->
    <div class="flex items-center gap-1.5">
        <!-- Sidebar Menu -->
        <x-admin::layouts.sidebar.mobile />

        <!-- TXN: pin / unpin the desktop sidebar (txnToggleSidebar in layouts/index). -->
        <button
            type="button"
            class="txn-sidebar-toggle"
            onclick="txnToggleSidebar()"
            title="Pin or unpin the sidebar (icons + text)"
            aria-label="Pin or unpin the sidebar"
        >
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M4 6h16M4 12h16M4 18h16"/>
            </svg>
        </button>

        <a href="{{ route('admin.dashboard.index') }}">
            @if ($logo = core()->getConfigData('general.general.admin_logo.logo_image'))
                <img
                    class="h-10"
                    src="{{ Storage::url($logo) }}"
                    alt="TXN Logo"
                />
            @else
                <img
                    class="h-10 max-sm:hidden"
                    src="{{ request()->cookie('dark_mode') ? vite()->asset('images/dark-logo.svg') : vite()->asset('images/logo.svg') }}"
                    id="logo-image"
                    alt="TXN Logo"
                />

                <img
                    class="h-10 sm:hidden"
                    src="{{ request()->cookie('dark_mode') ? vite()->asset('images/mobile-dark-logo.svg') : vite()->asset('images/mobile-light-logo.svg') }}"
                    id="logo-image"
                    alt="TXN Logo"
                />
            @endif
        </a>
    </div>

    <!-- TXN: a worker (My work only, WorkerPortal) gets no search or quick create. -->
    @unless (\Webkul\Admin\Support\Portal\WorkerPortal::isPortalOnly(auth()->guard('user')->user()))
    <div class="flex items-center gap-1.5 max-md:hidden">
        <!-- Mega Search Bar -->
        @include('admin::components.layouts.header.desktop.mega-search')

        <!-- Quick Creation Bar -->
        @include('admin::components.layouts.header.quick-creation')
    </div>
    @endunless

    <div class="flex items-center gap-2.5">
        @unless (\Webkul\Admin\Support\Portal\WorkerPortal::isPortalOnly(auth()->guard('user')->user()))
        <div class="md:hidden">
            <!-- Mega Search Bar -->
            @include('admin::components.layouts.header.mobile.mega-search')
        </div>
        @endunless

        <!-- TXN: worker schedules and routes, one click from every page. -->
        @if (bouncer()->hasPermission('worker_schedules'))
            <a href="{{ route('admin.contacts.workers.go_schedule') }}" class="secondary-button whitespace-nowrap max-md:hidden" title="This week's schedule (switch workers on the page)">
                Workers Schedules
            </a>
        @endif

        @if (bouncer()->hasPermission('worker_routes'))
            <a href="{{ route('admin.contacts.workers.go_routes') }}" class="secondary-button whitespace-nowrap max-md:hidden" title="Today's routes of all workers on the map">
                Workers Routes
            </a>
        @endif

        <!-- TXN: Cal.com sync on every page (same action as the button on
             the Workers list, a worker's Schedule and the Person page). -->
        @if (bouncer()->hasPermission('contacts.persons.view'))
            <form method="POST" action="{{ route('admin.contacts.calcom_sync') }}" class="flex max-md:hidden">
                @csrf

                <button type="submit" class="secondary-button whitespace-nowrap" title="Copy new, moved and cancelled Cal.com bookings into Krayin">
                    Sync Cal.com
                </button>
            </form>
        @endif

        <!-- Dark mode -->
        <v-dark>
            <div class="flex">
                <span
                    class="{{ request()->cookie('dark_mode') ? 'icon-light' : 'icon-dark' }} p-1.5 rounded-md text-2xl cursor-pointer transition-all hover:bg-gray-100 dark:hover:bg-gray-950"
                ></span>
            </div>
        </v-dark>

        @unless (\Webkul\Admin\Support\Portal\WorkerPortal::isPortalOnly(auth()->guard('user')->user()))
        <div class="md:hidden">
            <!-- Quick Creation Bar -->
            @include('admin::components.layouts.header.quick-creation')
        </div>
        @endunless
        
        <!-- TXN: Reminders (office staff, own reminders). The number = reminders ringing now, kept up to date by reminders/popup. -->
        @if (\Webkul\Admin\Support\Reminders\Reminders::ready() && \Webkul\Admin\Support\Reminders\Reminders::allowed(auth()->guard('user')->user()))
            @php($txnRemCount = \Illuminate\Support\Facades\DB::table('txn_reminders')->where('user_id', auth()->guard('user')->id())->whereNull('done_at')->whereNotNull('ringing_at')->count())
            <div @class(['txn-rem', 'is-ringing' => $txnRemCount > 0]) v-pre>
                <a href="{{ route('admin.reminders.index') }}" class="txn-head-icon" aria-label="Reminders" title="Reminders">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M5 3 2 6M19 3l3 3"/></svg>
                    <span class="txn-rem-count" id="txn-rem-count" @if (! $txnRemCount) hidden @endif>{{ $txnRemCount > 99 ? '99+' : $txnRemCount }}</span>
                </a>
            </div>
        @endif

        <!-- TXN: the bell, notifications inside Krayin (visits booked / moved / cancelled, "Can't finish").
             The list loads when it opens; the number is kept up to date with the unread counts (layouts/index). -->
        @php($txnBellCount = \Webkul\Admin\Support\Portal\Notifications::unreadCount((int) auth()->guard('user')->id()))
        <div class="txn-bell" v-pre>
            <button type="button" class="txn-head-icon txn-bell-btn" id="txn-bell-btn" aria-label="Notifications" aria-haspopup="true" aria-expanded="false" title="Notifications">
                <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
                <span class="txn-bell-count" id="txn-bell-count" @if (! $txnBellCount) hidden @endif>{{ $txnBellCount > 99 ? '99+' : $txnBellCount }}</span>
            </button>
            <div class="txn-bell-panel" id="txn-bell-panel" data-url="{{ route('admin.notifications.list') }}" hidden></div>
        </div>

        <!-- Admin profile -->
        <x-admin::dropdown position="bottom-{{ in_array(app()->getLocale(), ['fa', 'ar']) ? 'left' : 'right' }}">
            <x-slot:toggle>
                @php($user = auth()->guard('user')->user())

                @if ($user->image)
                    <button class="flex h-9 w-9 cursor-pointer overflow-hidden rounded-full hover:opacity-80 focus:opacity-80">
                        <img
                            src="{{ $user->image_url }}"
                            class="h-full w-full object-cover"
                        />
                    </button>
                @else
                    <button class="flex h-9 w-9 cursor-pointer items-center justify-center rounded-full bg-pink-400 font-semibold leading-6 text-white">
                        {{ substr($user->name, 0, 1) }}
                    </button>
                @endif
            </x-slot>

            <!-- Admin Dropdown -->
            <x-slot:content class="mt-2 border-t-0 !p-0">
                <div class="flex items-center gap-1.5 border border-x-0 border-b-gray-300 px-5 py-2.5 dark:border-gray-800">
                    <img
                        src="{{ url('cache/logo.png') }}"
                        width="24"
                        height="24"
                    />

                    <!-- Version -->
                    <p class="text-gray-400">
                        @lang('admin::app.layouts.app-version', ['version' => core()->version()])
                    </p>
                </div>

                <div class="grid gap-1 pb-2.5">
                    <a
                        class="cursor-pointer px-5 py-2 text-base text-gray-800 hover:bg-gray-100 dark:text-white dark:hover:bg-gray-950"
                        href="{{ route('admin.user.account.edit') }}"
                    >
                        @lang('admin::app.layouts.my-account')
                    </a>

                    <!-- TXN: the user's own sidebar order and hidden items -->
                    <a
                        class="cursor-pointer px-5 py-2 text-base text-gray-800 hover:bg-gray-100 dark:text-white dark:hover:bg-gray-950"
                        href="{{ route('admin.sidebar.edit') }}"
                    >
                        Customize sidebar
                    </a>

                    <!--Admin logout-->
                    <x-admin::form
                        method="DELETE"
                        action="{{ route('admin.session.destroy') }}"
                        id="adminLogout"
                    >
                    </x-admin::form>

                    <a
                        class="cursor-pointer px-5 py-2 text-base text-gray-800 hover:bg-gray-100 dark:text-white dark:hover:bg-gray-950"
                        href="{{ route('admin.session.destroy') }}"
                        onclick="event.preventDefault(); document.getElementById('adminLogout').submit();"
                    >
                        @lang('admin::app.layouts.sign-out')
                    </a>
                </div>
            </x-slot>
        </x-admin::dropdown>
    </div>
</header>

@pushOnce('scripts')
    <script
        type="text/x-template"
        id="v-dark-template"
    >
        <div class="flex">
            <span
                class="cursor-pointer rounded-md p-1.5 text-2xl transition-all hover:bg-gray-100 dark:hover:bg-gray-950"
                :class="[isDarkMode ? 'icon-light' : 'icon-dark']"
                @click="toggle"
            ></span>
        </div>
    </script>

    <script type="module">
        app.component('v-dark', {
            template: '#v-dark-template',

            data() {
                return {
                    isDarkMode: {{ request()->cookie('dark_mode') ?? 0 }},

                    logo: "{{ vite()->asset('images/logo.svg') }}",

                    dark_logo: "{{ vite()->asset('images/dark-logo.svg') }}",
                };
            },

            methods: {
                toggle() {
                    this.isDarkMode = parseInt(this.isDarkModeCookie()) ? 0 : 1;

                    var expiryDate = new Date();

                    expiryDate.setMonth(expiryDate.getMonth() + 1);

                    document.cookie = 'dark_mode=' + this.isDarkMode + '; path=/; expires=' + expiryDate.toGMTString();

                    document.documentElement.classList.toggle('dark', this.isDarkMode === 1);

                    if (this.isDarkMode) {
                        this.$emitter.emit('change-theme', 'dark');
                    } else {
                        this.$emitter.emit('change-theme', 'light');
                    }

                    const logoImage = document.getElementById('logo-image');

                    if (logoImage) {
                        logoImage.src = this.isDarkMode ? this.dark_logo : this.logo;
                    }
                },

                isDarkModeCookie() {
                    const cookies = document.cookie.split(';');

                    for (const cookie of cookies) {
                        const [name, value] = cookie.trim().split('=');

                        if (name === 'dark_mode') {
                            return value;
                        }
                    }

                    return 0;
                },
            },
        });
    </script>
@endPushOnce
