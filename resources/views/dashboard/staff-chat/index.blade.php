@extends('layouts.master')

@section('title', __('Staff Chat'))

@section('content')
    <div class="container-xxl flex-grow-1 container-p-y">
        <div class="card mx-auto" style="max-width: 850px;">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4 class="mb-0">{{ __('Staff Chat') }}</h4>
                <button type="button" id="older-messages" class="btn btn-sm btn-outline-secondary" hidden>{{ __('Load older') }}</button>
            </div>
            <ol id="staff-messages" class="list-unstyled border-top border-bottom mb-0 p-4 overflow-auto" style="height: min(55vh, 540px);" aria-label="{{ __('Staff messages') }}"></ol>
            <form id="staff-chat-form" class="card-body">
                @csrf
                <label for="staff-message" class="visually-hidden">{{ __('Message') }}</label>
                <div class="input-group">
                    <input id="staff-message" class="form-control" required maxlength="2000" placeholder="{{ __('Write a message') }}">
                    <button type="submit" class="btn btn-primary">{{ __('Send') }}</button>
                </div>
                <div id="staff-chat-error" class="text-danger mt-2" role="status"></div>
            </form>
        </div>
    </div>
@endsection

@section('script')
<script>
    (() => {
        const messages = document.getElementById('staff-messages');
        const form = document.getElementById('staff-chat-form');
        const input = document.getElementById('staff-message');
        const error = document.getElementById('staff-chat-error');
        const older = document.getElementById('older-messages');
        const url = @json(route('dashboard.staff-chat.messages'));
        const seen = new Set();
        let firstId;
        let syncedId = null;
        let syncing = false;

        function addMessage(message) {
            if (seen.has(message.id)) return;
            seen.add(message.id);
            firstId = Math.min(firstId ?? message.id, message.id);

            const row = document.createElement('li');
            row.dataset.messageId = message.id;
            row.className = 'mb-3';
            const name = document.createElement('strong');
            name.textContent = message.sender_name;
            const time = document.createElement('small');
            time.className = 'ms-2 text-muted';
            time.textContent = new Date(message.created_at).toLocaleString();
            const text = document.createElement('div');
            text.className = 'text-break';
            text.textContent = message.message;
            row.append(name, time, text);
            const next = Array.from(messages.children).find(item => Number(item.dataset.messageId) > message.id);
            messages.insertBefore(row, next ?? null);
        }

        async function load(before) {
            older.disabled = true;
            try {
                const response = await fetch(before ? `${url}?before=${before}` : url, { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const data = await response.json();
                const height = messages.scrollHeight;
                data.messages.forEach(addMessage);
                if (before || syncedId === null) older.hidden = !data.has_older;
                if (!before) syncedId = Math.max(syncedId ?? 0, data.messages.at(-1)?.id ?? 0);
                messages.scrollTop = before ? messages.scrollTop + messages.scrollHeight - height : messages.scrollHeight;
            } catch {
                error.textContent = @json(__('Could not load messages.'));
            } finally {
                older.disabled = false;
            }
        }

        async function catchUp() {
            if (syncing) return;
            syncing = true;
            try {
                if (syncedId === null) {
                    await load();
                    return;
                }
                let more;
                do {
                    const response = await fetch(`${url}?after=${syncedId}`, { headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error();
                    const data = await response.json();
                    data.messages.forEach(addMessage);
                    syncedId = data.messages.at(-1)?.id ?? syncedId;
                    more = data.has_newer;
                } while (more);
                messages.scrollTop = messages.scrollHeight;
            } catch {
                error.textContent = @json(__('Could not sync messages.'));
            } finally {
                syncing = false;
            }
        }

        older.addEventListener('click', () => load(firstId));
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const message = input.value.trim();
            if (!message) return;
            const button = form.querySelector('button');
            button.disabled = true;
            error.textContent = '';
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
                    body: JSON.stringify({ message })
                });
                if (!response.ok) throw new Error();
                addMessage((await response.json()).message);
                if (input.value.trim() === message) input.value = '';
                messages.scrollTop = messages.scrollHeight;
            } catch {
                error.textContent = @json(__('Could not send the message.'));
            } finally {
                button.disabled = false;
            }
        });

        const initial = load();
        window.onUrbanEchoReady(echo => {
            echo.private('staff-chat').listen('.staff.message', message => {
                const nearBottom = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 50;
                addMessage(message);
                if (nearBottom) messages.scrollTop = messages.scrollHeight;
            }).subscribed(() => initial.then(catchUp));
        });
    })();
</script>
@endsection
