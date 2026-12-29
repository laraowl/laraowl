// The page and inbox share a private subscription. Leave only after both unmount.
const subscribers = new Map<string, number>();
export function projectChannel(id: string | number) {
    const echo = window.Echo;
    const name = 'project.' + id;
    const channel = echo.private(name);
    subscribers.set(name, (subscribers.get(name) ?? 0) + 1);
    let active = true;

    return {
        channel,
        connection: echo.connector?.pusher?.connection,
        release() {
            if (!active) {
                return;
            }

            active = false;
            const remaining = (subscribers.get(name) ?? 1) - 1;

            if (remaining) {
                subscribers.set(name, remaining);
            } else {
                subscribers.delete(name);
                echo.leaveChannel('private-' + name);
            }
        },
    };
}
