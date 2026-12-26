import { Cpu, Database } from 'lucide-react';
import { runtimeDetails } from '@/lib/telemetry-details';

export function RuntimeBadges({
    payload,
}: {
    payload: Record<string, unknown>;
}) {
    const { name, version, laravel } = runtimeDetails(payload);
    const badge =
        'flex items-center gap-1.5 rounded-full border border-border/60 bg-muted/20 px-3 py-1 text-[11px] font-semibold text-muted-foreground';

    return (
        <div className="flex flex-wrap items-center gap-2">
            {name && (
                <span
                    className={badge}
                    title={
                        name === 'Rust' ? 'Rust compiler version' : undefined
                    }
                >
                    <Cpu className="size-3" />
                    {name}
                    {version ? ' ' + version : ''}
                </span>
            )}
            {laravel && (
                <span className={badge}>
                    <Database className="size-3" />
                    Laravel{name === 'Go' || name === 'Rust'
                        ? ' ' + name
                        : ''}{' '}
                    {laravel}
                </span>
            )}
            {!name && !laravel && (
                <span className="text-xs text-muted-foreground">
                    Runtime not captured
                </span>
            )}
        </div>
    );
}
