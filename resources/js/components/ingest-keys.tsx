import { displayTime, useDisplayZone } from '@/lib/display-time';
import { router } from '@inertiajs/react';
import { Check, Copy, KeyRound, Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { copyInput } from '@/lib/copy-input';

type KeyInfo = {
    id: number | 'legacy';
    name: string;
    prefix: string;
    expires_at: string | null;
};

type Props = { endpoint: string; keys: KeyInfo[]; legacy: boolean };

export function IngestKeys({ endpoint, keys, legacy }: Props) {
    const displayZone = useDisplayZone();
    const [name, setName] = useState('');
    const [days, setDays] = useState('90');
    const [busy, setBusy] = useState(false);
    const [revealed, setRevealed] = useState('');
    const [target, setTarget] = useState<KeyInfo | null>(null);
    const list: KeyInfo[] = [...keys];

    if (legacy) {
        list.push({
            id: 'legacy',
            name: 'Legacy project token',
            prefix: '',
            expires_at: null,
        });
    }

    async function change(key?: KeyInfo) {
        if (busy) {
            return;
        }

        setBusy(true);

        try {
            const response = await fetch(
                key ? endpoint + '/' + key.id : endpoint,
                {
                    method: key ? 'DELETE' : 'POST',
                    headers: {
                        'X-CSRF-TOKEN':
                            document.querySelector<HTMLMetaElement>(
                                'meta[name="csrf-token"]',
                            )?.content ?? '',
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    cache: 'no-store',
                    redirect: 'error',
                    body: key
                        ? undefined
                        : JSON.stringify({
                              name,
                              expires_in_days: days ? Number(days) : null,
                          }),
                },
            );

            if (!response.ok) {
                toast.error(
                    response.status === 429
                        ? 'Too many requests. Try again in a minute.'
                        : 'Could not update keys. Check your access and try again.',
                );

                return;
            }

            if (key) {
                setTarget(null);
                toast.success('Key revoked');
            } else {
                const created: { token: string } = await response.json();
                setName('');
                setRevealed(created.token);
            }

            router.reload({ only: ['ingest_keys', 'legacy_key_active'] });
        } catch {
            toast.error(
                'Unable to confirm the change. Refresh the key list before trying again.',
            );
        } finally {
            setBusy(false);
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>Ingestion keys</CardTitle>
                <CardDescription>
                    These keys can only send telemetry to this project. To
                    rotate a key, create a replacement and update your
                    application before revoking the old key.
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-6">
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void change();
                    }}
                >
                    <div className="min-w-40 flex-1 space-y-2">
                        <Label htmlFor="ingest-key-name">Key name</Label>
                        <Input
                            id="ingest-key-name"
                            placeholder="Production worker"
                            required
                            maxLength={80}
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="ingest-key-life">Expires in</Label>
                        <select
                            id="ingest-key-life"
                            className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                            value={days}
                            onChange={(e) => setDays(e.target.value)}
                        >
                            <option value="30">30 days</option>
                            <option value="90">90 days</option>
                            <option value="365">365 days</option>
                            <option value="">Never</option>
                        </select>
                    </div>
                    <Button disabled={busy || !name.trim()}>
                        <Plus />
                        Create key
                    </Button>
                </form>
                <div className="divide-y">
                    {list.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            Create your first key to connect an application.
                        </p>
                    )}
                    {list.map((key) => (
                        <div
                            key={key.id}
                            className="flex items-center gap-3 py-4"
                        >
                            <KeyRound className="size-4 shrink-0 text-muted-foreground" />
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm font-medium">
                                    {key.name}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {key.prefix && (
                                        <code>{key.prefix}… · </code>
                                    )}
                                    {key.expires_at
                                        ? 'Expires ' +
                                          displayTime(
                                              key.expires_at,
                                              displayZone,
                                              'full',
                                          )
                                        : 'No expiry'}
                                </p>
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={busy}
                                onClick={() => setTarget(key)}
                            >
                                Revoke
                            </Button>
                        </div>
                    ))}
                </div>
                <Dialog
                    open={!!revealed}
                    onOpenChange={(open) => {
                        if (!open) {
                            setRevealed('');
                        }
                    }}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Copy your new key</DialogTitle>
                            <DialogDescription>
                                Save this value as LARAOWL_TOKEN on your
                                application server. You will only see it once.
                            </DialogDescription>
                        </DialogHeader>
                        {revealed && <NewKeyField token={revealed} />}
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setRevealed('')}
                        >
                            Done
                        </Button>
                    </DialogContent>
                </Dialog>
                <Dialog
                    open={!!target}
                    onOpenChange={(open) => {
                        if (!open) {
                            setTarget(null);
                        }
                    }}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Revoke {target?.name}?</DialogTitle>
                            <DialogDescription>
                                Applications still using this key will stop
                                sending data. This cannot be undone.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="flex justify-end gap-2">
                            <Button
                                variant="outline"
                                onClick={() => setTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={busy}
                                onClick={() => {
                                    if (target) {
                                        void change(target);
                                    }
                                }}
                            >
                                Revoke key
                            </Button>
                        </div>
                    </DialogContent>
                </Dialog>
            </CardContent>
        </Card>
    );
}

function NewKeyField({ token }: { token: string }) {
    const input = useRef<HTMLInputElement>(null);
    const [status, setStatus] = useState<
        'idle' | 'copying' | 'copied' | 'manual'
    >('idle');

    async function copy() {
        if (!input.current || status === 'copying') {
            return;
        }

        setStatus('copying');
        setStatus((await copyInput(input.current)) ? 'copied' : 'manual');
    }

    return (
        <div className="min-w-0 space-y-2">
            <div className="flex gap-2">
                <Input
                    ref={input}
                    readOnly
                    aria-label="New ingestion key"
                    value={token}
                    className="font-mono text-xs"
                    onFocus={(event) => event.currentTarget.select()}
                />
                <Button
                    type="button"
                    onClick={copy}
                    disabled={status === 'copying'}
                    className="min-w-24"
                >
                    {status === 'copied' ? <Check /> : <Copy />}
                    <span aria-live="polite">
                        {status === 'copied' ? 'Copied' : 'Copy'}
                    </span>
                </Button>
            </div>
            {status === 'manual' && (
                <p role="alert" className="text-sm text-muted-foreground">
                    Automatic copy failed. Copy the selected key using Ctrl+C,
                    ⌘C, or your device’s Copy menu.
                </p>
            )}
        </div>
    );
}
