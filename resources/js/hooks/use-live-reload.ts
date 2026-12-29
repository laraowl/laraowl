import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { projectChannel } from '@/hooks/project-channel';

export function useLiveReload(
    projectId: number | string | undefined,
    intervalMs = 5000,
): void {
    const { props, component } = usePage();
    const historical =
        component !== 'projects/issues/index' && props.period === 'custom';
    useEffect(() => {
        if (!projectId || !window.Echo || historical) {
            return;
        }

        let timer: ReturnType<typeof setTimeout> | undefined;
        let last = 0,
            pending = false,
            busy = false,
            disposed = false;
        const flush = () => {
            if (!pending || disposed || document.hidden || busy || timer) {
                return;
            }

            const remaining = last + intervalMs - Date.now();

            if (remaining > 0) {
                timer = setTimeout(() => {
                    timer = undefined;
                    flush();
                }, remaining);

                return;
            }

            pending = false;
            busy = true;
            last = Date.now();
            router.reload({
                except: [
                    'auth',
                    'currentTeam',
                    'teams',
                    'projects',
                    'breadcrumbs',
                    'sidebarOpen',
                    'team_members',
                    'filters',
                ],
                onFinish: () => {
                    busy = false;
                    flush();
                },
            });
        };
        const schedule = () => {
            pending = true;
            flush();
        };
        const { channel, connection, release } = projectChannel(projectId);
        channel.listen('.ProjectDataIngested', schedule);
        connection?.bind('connected', schedule);
        document.addEventListener('visibilitychange', flush);

        return () => {
            disposed = true;
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', flush);
            connection?.unbind('connected', schedule);
            channel.stopListening('.ProjectDataIngested', schedule);
            release();
        };
    }, [projectId, intervalMs, historical, component]);
}
