import { router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Bell,
    Globe,
    Loader2,
    Mail,
    MessageSquare,
    Pencil,
    Play,
    Plug,
    Send,
    Settings2,
    Trash2,
    Zap,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export type Channel = {
    id: number;
    name: string;
    type: string;
    is_enabled: boolean;
    status: string;
};
export type Driver = {
    id: string;
    name: string;
    fields: {
        name: string;
        label: string;
        type: string;
        placeholder: string;
    }[];
};

const services = [
    {
        id: 'slack',
        name: 'Slack',
        desc: 'Send interactive alerts to your Slack workspace.',
        color: 'from-orange-500/20 to-pink-500/20',
        icon: MessageSquare,
    },
    {
        id: 'discord',
        name: 'Discord',
        desc: 'Send alerts to your Discord server using a webhook.',
        color: 'from-indigo-500/20 to-blue-500/20',
        icon: Send,
    },
    {
        id: 'telegram',
        name: 'Telegram',
        desc: 'Send alerts to your Telegram chat bot.',
        color: 'from-sky-500/20 to-blue-500/20',
        icon: Globe,
    },
    {
        id: 'webhook',
        name: 'Webhook',
        desc: 'Send a payload to any HTTP endpoint.',
        color: 'from-emerald-500/20 to-teal-500/20',
        icon: Zap,
    },
    {
        id: 'email',
        name: 'Email',
        desc: 'Send an email to any address.',
        color: 'from-purple-500/20 to-indigo-500/20',
        icon: Mail,
    },
    {
        id: 'gotify',
        name: 'Gotify',
        desc: 'Push alerts to your self-hosted Gotify server.',
        color: 'from-lime-500/20 to-green-500/20',
        icon: Bell,
    },
];
const iconMap: Record<string, typeof Bell> = {
    slack: MessageSquare,
    discord: MessageSquare,
    webhook: Globe,
    telegram: Send,
    email: Mail,
    gotify: Bell,
};

type Editor = { driver: Driver; channel?: Channel };
type Props = {
    base: string;
    integrations: Channel[];
    drivers: Driver[];
    smtpReady: boolean;
};

export function ProjectIntegrations({
    base,
    integrations,
    drivers,
    smtpReady,
}: Props) {
    const [editor, setEditor] = useState<Editor>();
    const [testingId, setTestingId] = useState<number>();
    function handleTestIntegration(id: number) {
        setTestingId(id);
        router.post(
            base + '/' + id + '/test',
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Test sent');
                },
                onError: () => {
                    toast.error('Could not send test');
                },
                onFinish: () => setTestingId(undefined),
            },
        );
    }
    function handleDeleteIntegration(id: number) {
        if (
            !window.confirm('Are you sure you want to delete this integration?')
        ) {
            return;
        }

        router.delete(base + '/' + id, {
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Integration deleted');
            },
            onError: () => {
                toast.error('Could not delete integration');
            },
        });
    }

    return (
        <>
            <Tabs defaultValue="marketplace" className="w-full">
                <div className="mb-8 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 className="text-2xl font-black tracking-tight text-foreground">
                            Integrations
                        </h2>
                        <p className="mt-1 text-xs font-medium text-muted-foreground">
                            Connect your favorite tools and manage your project
                            connections.
                        </p>
                    </div>
                    <TabsList className="rounded-xl border border-border bg-muted p-1">
                        <TabsTrigger
                            value="marketplace"
                            className="h-9 rounded-lg px-3 text-[10px] font-black tracking-widest uppercase sm:px-6"
                        >
                            Marketplace
                        </TabsTrigger>
                        <TabsTrigger
                            value="configurations"
                            className="h-9 rounded-lg px-3 text-[10px] font-black tracking-widest uppercase sm:px-6"
                        >
                            Configurations
                            {(integrations?.length || 0) > 0 && (
                                <Badge className="ml-2 h-4 border-none bg-primary/20 px-1 text-[8px] text-primary">
                                    {integrations.length}
                                </Badge>
                            )}
                        </TabsTrigger>
                    </TabsList>
                </div>

                <TabsContent value="marketplace">
                    <div className="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">
                        {drivers.map((driver) => {
                            const item = services.find(
                                (service) => service.id === driver.id,
                            ) ?? {
                                id: driver.id,
                                name: driver.name,
                                desc:
                                    'Connect ' +
                                    driver.name +
                                    ' to your project.',
                                color: 'from-primary/20 to-transparent',
                                icon: Plug,
                            };

                            const isConfigured = integrations?.some(
                                (int) => int.type === item.id,
                            );

                            return (
                                <Card
                                    key={item.id}
                                    className="group relative overflow-hidden border-border bg-card shadow-2xl transition-all duration-500 hover:border-primary/50"
                                >
                                    {/* Glow Effect */}
                                    <div
                                        className={`absolute -top-10 -left-10 h-32 w-32 bg-gradient-to-br ${item.color} opacity-50 blur-[60px] transition-opacity group-hover:opacity-100`}
                                    />

                                    <CardContent className="relative z-10 p-8">
                                        <div className="mb-6 flex items-start justify-between">
                                            <div className="flex h-14 w-14 items-center justify-center rounded-2xl border border-border bg-muted shadow-inner transition-transform duration-500 group-hover:scale-110">
                                                <item.icon className="h-7 w-7 text-primary" />
                                            </div>
                                            <Button
                                                variant="outline"
                                                className="h-8 rounded-lg border-border text-[10px] font-black tracking-widest uppercase transition-all hover:bg-primary hover:text-primary-foreground"
                                                onClick={() =>
                                                    setEditor({ driver })
                                                }
                                            >
                                                {isConfigured
                                                    ? 'Add More'
                                                    : 'Install'}
                                            </Button>
                                        </div>
                                        <div>
                                            <h3 className="mb-2 text-xl font-black text-foreground">
                                                {item.name}
                                            </h3>
                                            <p className="text-xs leading-relaxed font-medium text-muted-foreground">
                                                {item.desc}
                                            </p>
                                        </div>
                                    </CardContent>
                                </Card>
                            );
                        })}
                    </div>
                </TabsContent>

                <TabsContent value="configurations">
                    {integrations.length > 0 ? (
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {integrations.map((int) => {
                                const Icon = iconMap[int.type] || Plug;
                                const driver = drivers.find(
                                    (type) => type.id === int.type,
                                );

                                return (
                                    <Card
                                        key={int.id}
                                        className="group border-border bg-card transition-all hover:bg-muted/30"
                                    >
                                        <CardContent className="p-5">
                                            <div className="mb-4 flex items-center gap-3">
                                                <div className="flex h-10 w-10 items-center justify-center rounded-xl border border-border bg-muted">
                                                    <Icon className="h-5 w-5 text-primary" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center gap-2">
                                                        <h3 className="truncate text-sm font-bold text-foreground">
                                                            {int.name}
                                                        </h3>
                                                        {int.status ===
                                                            'failing' && (
                                                            <TooltipProvider>
                                                                <Tooltip>
                                                                    <TooltipTrigger aria-label="Connection failed">
                                                                        <AlertCircle className="h-3.5 w-3.5 animate-pulse text-red-500" />
                                                                    </TooltipTrigger>
                                                                    <TooltipContent className="border-none bg-red-500 text-[10px] text-white">
                                                                        {
                                                                            'Connection failed'
                                                                        }
                                                                    </TooltipContent>
                                                                </Tooltip>
                                                            </TooltipProvider>
                                                        )}
                                                    </div>
                                                    <p className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                        {int.type}
                                                    </p>
                                                </div>
                                                <Badge
                                                    className={
                                                        int.is_enabled
                                                            ? int.status ===
                                                              'failing'
                                                                ? 'border-none bg-red-500/10 text-red-500'
                                                                : 'border-none bg-emerald-500/10 text-emerald-500'
                                                            : 'border-none bg-muted text-muted-foreground'
                                                    }
                                                >
                                                    {int.is_enabled
                                                        ? int.status ===
                                                          'failing'
                                                            ? 'Failing'
                                                            : 'Enabled'
                                                        : 'Off'}
                                                </Badge>
                                            </div>
                                            <div className="flex gap-2">
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={
                                                        testingId !==
                                                            undefined ||
                                                        !int.is_enabled ||
                                                        !driver ||
                                                        (int.type === 'email' &&
                                                            !smtpReady)
                                                    }
                                                    onClick={() =>
                                                        handleTestIntegration(
                                                            int.id,
                                                        )
                                                    }
                                                    className={`h-8 flex-1 gap-1.5 rounded-lg border border-border/50 text-[10px] font-black tracking-widest uppercase transition-all ${testingId === int.id ? 'bg-primary/10 text-primary' : 'bg-muted hover:text-emerald-400'}`}
                                                >
                                                    {testingId === int.id ? (
                                                        <Loader2 className="h-3 w-3 animate-spin" />
                                                    ) : (
                                                        <Play className="h-3 w-3" />
                                                    )}
                                                    {testingId === int.id
                                                        ? 'Verifying...'
                                                        : 'Test Connection'}
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        'Edit ' + int.name
                                                    }
                                                    disabled={!driver}
                                                    onClick={() =>
                                                        driver &&
                                                        setEditor({
                                                            driver,
                                                            channel: int,
                                                        })
                                                    }
                                                    className="h-8 w-8 rounded-lg border border-border/50 text-blue-400 hover:bg-blue-400/10"
                                                >
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        'Delete ' + int.name
                                                    }
                                                    onClick={() =>
                                                        handleDeleteIntegration(
                                                            int.id,
                                                        )
                                                    }
                                                    className="h-8 w-8 rounded-lg border border-border/50 text-red-500 hover:bg-red-500/10"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </div>
                                        </CardContent>
                                    </Card>
                                );
                            })}
                        </div>
                    ) : (
                        <div className="rounded-3xl border border-dashed border-border bg-card py-24 text-center">
                            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-muted">
                                <Settings2 className="h-8 w-8 text-muted-foreground opacity-20" />
                            </div>
                            <h3 className="text-lg font-black text-foreground">
                                No active connections
                            </h3>
                            <p className="mx-auto mt-2 max-w-xs text-xs text-muted-foreground">
                                Head over to the Marketplace to connect your
                                first service.
                            </p>
                        </div>
                    )}
                </TabsContent>
            </Tabs>
            {editor && (
                <ConnectionDialog
                    base={base}
                    selection={editor}
                    close={() => setEditor(undefined)}
                />
            )}
        </>
    );
}

function ConnectionDialog({
    base,
    selection: { driver, channel },
    close,
}: {
    base: string;
    selection: Editor;
    close: () => void;
}) {
    const form = useForm({
        name: channel?.name ?? driver.name,
        type: driver.id,
        is_enabled: channel?.is_enabled ?? true,
        data: {} as Record<string, string>,
    });

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) {
                    close();
                }
            }}
        >
            <DialogContent className="max-h-[90dvh] overflow-y-auto border-border bg-background text-foreground">
                <DialogHeader>
                    <DialogTitle>
                        {channel ? 'Edit Connection' : 'Connect New Service'}
                    </DialogTitle>
                    <DialogDescription>
                        {channel
                            ? 'Leave fields blank to keep saved values.' +
                              (driver.id === 'gotify'
                                  ? ' Changing the Gotify server requires a new app token.'
                                  : '')
                            : 'Configure your ' + driver.name + ' integration.'}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4 py-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => {
                                close();
                                toast.success(
                                    channel
                                        ? 'Integration updated'
                                        : 'Integration added',
                                );
                            },
                        };

                        if (channel) {
                            form.patch(base + '/' + channel.id, options);
                        } else {
                            form.post(base, options);
                        }
                    }}
                >
                    <label className="grid gap-2 text-sm font-medium">
                        Integration Name
                        <Input
                            required
                            maxLength={255}
                            className="border-border bg-muted"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                    </label>
                    {Object.values(form.errors).map((message, i) => (
                        <p
                            role="alert"
                            key={i}
                            className="text-sm text-destructive"
                        >
                            {message}
                        </p>
                    ))}
                    {driver.fields.map((field) => (
                        <label
                            className="grid gap-2 text-sm font-medium"
                            key={field.name}
                        >
                            {field.label}
                            <Input
                                type={field.type}
                                required={!channel}
                                autoComplete="off"
                                value={form.data.data[field.name] ?? ''}
                                onChange={(e) =>
                                    form.setData('data', {
                                        ...form.data.data,
                                        [field.name]: e.target.value,
                                    })
                                }
                                placeholder={
                                    channel ? 'Unchanged' : field.placeholder
                                }
                                className="border-border bg-muted"
                            />
                        </label>
                    ))}
                    {channel && (
                        <label className="flex items-center justify-between text-sm">
                            Integration enabled
                            <Switch
                                checked={form.data.is_enabled}
                                onCheckedChange={(v) =>
                                    form.setData('is_enabled', v)
                                }
                            />
                        </label>
                    )}
                    <div className="flex gap-3 pt-4">
                        <Button
                            type="button"
                            variant="ghost"
                            className="flex-1"
                            disabled={form.processing}
                            onClick={close}
                        >
                            Cancel
                        </Button>
                        <Button disabled={form.processing} className="flex-1">
                            {form.processing ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : channel ? (
                                'Save Changes'
                            ) : (
                                'Create Connection'
                            )}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
