<!doctype html>

<html lang="en" class="light-style layout-navbar-fixed layout-menu-fixed layout-compact" dir="ltr"
    data-theme="theme-default" data-assets-path="{{ asset('assets') }}/" data-template="vertical-menu-template" data-style="light">

<head>
    <title>{{ \App\Helpers\Helper::getCompanyName() }} - @yield('title')</title>
    @include('layouts.meta')
    @include('layouts.css')
    @yield('css')
    <script src="{{ asset('js/dispatch-realtime.js') }}"></script>
    <style>
        .menu-vertical .menu-item .menu-toggle::after {
            color: #fff;
        }
        .menu-inner-shadow{
            display: none !important;
        }
    </style>
</head>

<body>
    <!-- Layout wrapper -->
    <div class="layout-wrapper layout-content-navbar">
        <div class="layout-container">
            <!-- Menu -->
            @include('layouts.sidebar')
            <!-- / Menu -->

            <!-- Layout container -->
            <div class="layout-page">
                <!-- Navbar -->

                @include('layouts.header')

                <!-- / Navbar -->

                <!-- Content wrapper -->
                <div class="content-wrapper">
                    <div class="container-xxl flex-grow-1 container-p-y">
                        <!-- Basic Breadcrumb -->
                        <nav aria-label="breadcrumb">
                            <ol class="breadcrumb">
                                <li class="breadcrumb-item">
                                    <a href="{{ route('dashboard') }}">{{ __('Dashboard') }}</a>
                                </li>
                                @yield('breadcrumb-items')
                            </ol>
                        </nav>

                        <!-- Basic Breadcrumb -->

                        @yield('content')
                    </div>
                    <!-- Content -->
                    <!-- / Content -->

                    <!-- Footer -->
                    @include('layouts.footer')
                    <!-- / Footer -->

                    <div class="content-backdrop fade"></div>
                </div>
                <!-- Content wrapper -->
            </div>
            <!-- / Layout page -->
        </div>

        <!-- Overlay -->
        <div class="layout-overlay layout-menu-toggle"></div>

        <!-- Drag Target Area To SlideIn Menu On Small Screens -->
        <div class="drag-target"></div>
    </div>
    <!-- / Layout wrapper -->

    <!-- JS -->
    @include('layouts.script')
    <script>
        function updateTime() {
            fetch('/current-time')
                .then(response => response.json())
                .then(data => {
                    document.getElementById('current-time').textContent = data.time;
                })
                .catch(error => console.error('Error fetching time:', error));
        }
        // Update immediately and every minute
        updateTime();
        setInterval(updateTime, 60000);
    </script>
    <script src="https://cdn.jsdelivr.net/npm/pusher-js@8.4.0/dist/web/pusher.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/laravel-echo/1.16.1/echo.iife.min.js"></script>
    <script>
        $(document).ready(function() {
            window.Pusher = Pusher;
            window.Echo = new Echo({
                broadcaster: 'pusher',
                key: @json(config('broadcasting.connections.pusher.key')),
                wsHost: @json(config('broadcasting.connections.pusher.options.host')),
                wsPort: @json((int) config('broadcasting.connections.pusher.options.port')),
                wssPort: @json((int) config('broadcasting.connections.pusher.options.port')),
                forceTLS: @json(config('broadcasting.connections.pusher.options.scheme') === 'https'),
                enabledTransports: ['ws', 'wss'],
                disableStats: true,
                cluster: @json(config('broadcasting.connections.pusher.options.cluster', 'mt1')),
                authEndpoint: @json(url('/broadcasting/auth')),
                auth: {
                    headers: {
                        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
                    },
                },
            });

            window.dispatchEvent(new CustomEvent('urban:echo-ready', { detail: window.Echo }));

            // TEMP diagnostic -- remove once the intermittent "message sent
            // but didn't arrive live" issue is root-caused. Logs every
            // WebSocket connection state change (connecting/connected/
            // unavailable/failed/disconnected) with a timestamp, so when a
            // message goes missing we can check the console history and see
            // definitively whether the connection had dropped at that exact
            // moment, instead of inferring it indirectly.
            if (window.Echo.connector && window.Echo.connector.pusher) {
                window.Echo.connector.pusher.connection.bind('state_change', function (states) {
                    console.log('[pusher] ' + new Date().toISOString() + ' state: ' + states.previous + ' -> ' + states.current);
                });
                window.Echo.connector.pusher.connection.bind('error', function (err) {
                    console.error('[pusher] connection error', err);
                });
            }

            @auth
            window.Echo.private(@json('notifications.' . auth()->id()))
                .listen('NotificationEvent', (e) => {
                    fetchNotifications();
                });
            @endauth

            const notificationDropdown = $('.dropdown-notifications-list ul');
            const markAllAsReadButton = $('.dropdown-notifications-all');
            const notificationBadge = $('.badge-notifications'); // The red notification badge
            const unreadCountBadge = $('.badge-unread-count');

            // Get CSRF Token from Meta Tag
            const csrfToken = $('meta[name="csrf-token"]').attr('content');

            function timeAgo(date) {
                const now = new Date();
                const diffInSeconds = Math.floor((now - new Date(date)) / 1000);
                const diffInMinutes = Math.floor(diffInSeconds / 60);
                const diffInHours = Math.floor(diffInMinutes / 60);
                const diffInDays = Math.floor(diffInHours / 24);
                const diffInWeeks = Math.floor(diffInDays / 7);

                if (diffInSeconds < 60) {
                    return 'just now';
                } else if (diffInMinutes < 60) {
                    return `${diffInMinutes} minute${diffInMinutes > 1 ? 's' : ''} ago`;
                } else if (diffInHours < 24) {
                    return `${diffInHours} hour${diffInHours > 1 ? 's' : ''} ago`;
                } else if (diffInDays < 7) {
                    return `${diffInDays} day${diffInDays > 1 ? 's' : ''} ago`;
                } else if (diffInWeeks < 4) {
                    return `${diffInWeeks} week${diffInWeeks > 1 ? 's' : ''} ago`;
                } else {
                    return new Date(date).toLocaleString(); // fallback to default date
                }
            }
            const notificationViewRoute = @json(route('notification.click', ['id' => '__id__']));
            // Fetch notifications
            function fetchNotifications() {
                $.ajax({
                    url: '/get/notifications',
                    type: 'GET',
                    dataType: 'json',
                    success: function(response) {
                        // console.log('response', response);
                        const notifications = response.notifications;
                        notificationDropdown.empty(); // Clear existing notifications

                        let unreadCount = response.unreadNotificationsCount;

                        if (notifications.length === 0) {
                            notificationDropdown.append(
                                '<li class="list-group-item text-center text-muted">No notifications</li>'
                            );
                        } else {
                            $.each(notifications, function(index, notification) {
                                // if (!notification.read_at) {
                                //     unreadCount++; // Count unread notifications
                                // }
                                const link = notification.table_name !== null ?
                                    notificationViewRoute.replace('__id__', notification.id) :
                                    'javascript:void(0)';

                                const notificationItem = `
                                    <li class="list-group-item list-group-item-action dropdown-notifications-item ${notification.read_at ? 'marked-as-read' : ''}">
                                        <div class="d-flex">
                                            <a href="${link}">
                                                <div class="flex-grow-1">
                                                    <h6 class="mb-1 small">${notification.message}</h6>
                                                    <small class="text-muted">${timeAgo(notification.created_at)}</small>
                                                </div>
                                            </a>
                                            <div class="flex-shrink-0 dropdown-notifications-actions">
                                                <a href="javascript:void(0)" class="dropdown-notifications-read" data-id="${notification.id}">
                                                    <span class="badge badge-dot"></span>
                                                </a>
                                                <a href="javascript:void(0)" class="dropdown-notifications-archive" data-id="${notification.id}">
                                                    <span class="ti ti-x"></span>
                                                </a>
                                            </div>
                                        </div>
                                    </li>
                                `;
                                notificationDropdown.append(notificationItem);

                            });
                        }

                        // Hide or show the red badge based on unread count
                        if (unreadCount > 0) {
                            notificationBadge.show();
                            unreadCountBadge.text(`${unreadCount} New`).show();
                        } else {
                            notificationBadge.hide();
                            unreadCountBadge.hide();
                        }
                    },
                    error: function(error) {
                        console.error('Error fetching notifications:', error);
                    }
                });
            }

            // Mark a notification as read
            notificationDropdown.on('click', '.dropdown-notifications-read', function() {
                const notificationId = $(this).data('id');
                $.ajax({
                    url: `/notifications/${notificationId}/mark-as-read`,
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    success: function() {
                        fetchNotifications();
                    },
                    error: function(error) {
                        console.error('Error marking notification as read:', error);
                    }
                });
            });

            // Mark all notifications as read
            markAllAsReadButton.on('click', function() {
                $.ajax({
                    url: '/notifications/mark-all-as-read',
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    success: function() {
                        fetchNotifications();
                    },
                    error: function(error) {
                        console.error('Error marking all notifications as read:', error);
                    }
                });
            });

            // Archive (delete) a notification
            notificationDropdown.on('click', '.dropdown-notifications-archive', function() {
                const notificationId = $(this).data('id');
                $.ajax({
                    url: `/notifications/${notificationId}/delete`, // Change the endpoint to your delete API
                    type: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    success: function() {
                        fetchNotifications();
                    },
                    error: function(error) {
                        console.error('Error deleting notification:', error);
                    }
                });
            });

            // Fetch notifications on page load
            fetchNotifications();
        });
    </script>
</body>

</html>
