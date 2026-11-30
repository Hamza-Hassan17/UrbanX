window.onUrbanEchoReady = function (callback) {
    if (typeof window.Echo?.private === 'function') {
        callback(window.Echo);
    } else {
        window.addEventListener('urban:echo-ready', event => callback(event.detail), { once: true });
    }
};

window.watchDispatchDashboard = function (topics, refresh) {
    let queued = false;
    let inFlight = false;
    let timer;

    function requestRefresh() {
        queued = true;
        if (document.hidden || inFlight || timer !== undefined) return;

        timer = setTimeout(async () => {
            timer = undefined;
            if (document.hidden) return;

            queued = false;
            inFlight = true;
            try {
                await refresh();
            } finally {
                inFlight = false;
                if (queued) requestRefresh();
            }
        }, 1500);
    }

    window.onUrbanEchoReady(echo => {
        echo.private('dispatch-dashboard')
            .listen('.dispatch.changed', event => {
                if (topics.includes(event.topic)) requestRefresh();
            })
            .subscribed(requestRefresh);
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) requestRefresh();
    });
};
