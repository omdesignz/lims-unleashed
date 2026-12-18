import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

export function subscribe(userId, notify, onSubscribed) {
    const echo = new Echo({
        Pusher,
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    })
    const channel = `users.${userId}`
    const inbox = echo.private(channel)
    inbox.notification(notify)
    inbox.subscribed(onSubscribed)

    return () => {
        echo.leave(channel)
        echo.disconnect()
    }
}
