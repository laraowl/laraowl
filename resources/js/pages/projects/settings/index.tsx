import { Head, usePage, useForm, router } from '@inertiajs/react';

import {
    Zap,
    Plus,
    Trash2,
    ShieldAlert,
    Loader2,
    Globe,
    Terminal,
    Clock,
    AlertCircle,
    Info,
    Lock,
} from 'lucide-react';

import { useState } from 'react';
import { toast } from 'sonner';
import { CloudPromotion } from '@/components/cloud-promotion';
import { DependencyControls } from '@/components/dependency-settings';
import type { DependencySettings } from '@/components/dependency-settings';
import { IngestKeys } from '@/components/ingest-keys';
import { ProjectAlerts } from '@/components/project-alerts';
import type { AlertSection, AlertSettings } from '@/components/project-alerts';
import { ProjectIntegrations } from '@/components/project-integrations';
import { SecurityControls } from '@/components/security-settings';
import type { SecuritySettings } from '@/components/security-settings';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardHeader,
    CardTitle,
    CardDescription,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
    DialogDescription,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import type { SharedData } from '@/types';

const settingsTabs = [
    ['general', 'General'],
    ['integrations', 'Integrations'],
    ['alerts', 'Alerts'],
    ['security', 'Security'],
    ['dependencies', 'Dependencies'],
    ['thresholds', 'Thresholds'],
    ['api', 'API Keys'],
    ['cloudflare', 'Cloudflare'],
];

export default function ProjectSettings(
    page: AlertSettings & {
        dependencySettings?: DependencySettings;
        securitySettings?: SecuritySettings;
        canManageSecurity?: boolean;
    },
) {
    const security =
        page.manage && page.canManageSecurity !== false
            ? page.securitySettings
            : undefined;
    const tabs = settingsTabs.filter(
        ([id]) =>
            (page.manage || id === 'alerts') && (id !== 'security' || security),
    );
    const { url } = usePage();
    const current = new URL(url, 'http://localhost');
    const hash =
        current.hash.slice(1) ||
        (typeof window !== 'undefined' ? window.location.hash.slice(1) : '');
    const requested = current.searchParams.get('tab') || hash;
    const activeTab = !page.manage
        ? 'alerts'
        : requested === 'alerts' &&
            current.searchParams.get('section') === 'integrations'
          ? 'integrations'
          : tabs.some(([id]) => id === requested)
            ? requested
            : 'general';
    const section = current.searchParams.get('section') || hash;
    const alertSection =
        !page.manage || section === 'preferences'
            ? 'preferences'
            : section === 'history' || section === 'schedule'
              ? section
              : 'rules';
    const changeTab = (tab: string, subtab: AlertSection = 'rules') => {
        if (!page.manage) {
            return;
        }

        const query = new URLSearchParams();

        if (tab !== 'general') {
            query.set('tab', tab);
        }

        if (tab === 'alerts' && subtab !== 'rules') {
            query.set('section', subtab);
        }

        router.push({
            url: current.pathname + (query.size ? '?' + query.toString() : ''),
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <>
            <Head title="Project Settings" />
            <div className="animate-in space-y-8 duration-700 fade-in">
                <div>
                    <h1 className="text-3xl font-black tracking-tight text-foreground">
                        Project Settings
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {page.manage
                            ? 'Manage project details, integrations, alerts, thresholds and access keys.'
                            : 'Choose which alerts you receive for this project.'}
                    </p>
                </div>
                <Tabs
                    value={activeTab}
                    onValueChange={changeTab}
                    className="w-full min-w-0"
                >
                    <div className="mb-5 max-w-full overflow-x-auto">
                        <TabsList className="rounded-xl bg-muted p-1">
                            {tabs.map(([id, label]) => (
                                <TabsTrigger
                                    key={id}
                                    value={id}
                                    className="rounded-lg px-4 sm:px-6"
                                >
                                    {label}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </div>
                    {page.manage && page.integrations_base && (
                        <TabsContent
                            value="integrations"
                            className="min-w-0 space-y-12"
                        >
                            <ProjectIntegrations
                                key={page.integrations_base}
                                base={page.integrations_base}
                                integrations={page.integrations ?? []}
                                drivers={page.available_types ?? []}
                                smtpReady={page.smtp_ready}
                            />
                        </TabsContent>
                    )}
                    <TabsContent value="alerts" className="min-w-0">
                        <ProjectAlerts
                            page={page}
                            tab={alertSection}
                            onChange={(value) => changeTab('alerts', value)}
                        />
                    </TabsContent>
                    {page.manage && page.dependencySettings && (
                        <TabsContent value="dependencies" className="min-w-0">
                            <DependencyControls
                                key={current.pathname}
                                settings={page.dependencySettings}
                                endpoint={current.pathname + '/dependencies'}
                            />
                        </TabsContent>
                    )}
                    {security && (
                        <TabsContent value="security" className="min-w-0">
                            <SecurityControls
                                key={current.pathname}
                                settings={security}
                                endpoint={current.pathname + '/security'}
                            />
                        </TabsContent>
                    )}
                    {page.manage && <Management {...page} />}
                </Tabs>
            </div>
        </>
    );
}

function Management({ project, ingest_keys, legacy_key_active }: any) {
    const { props } = usePage<SharedData>();
    const teamSlug = props.currentTeam?.slug || '';

    const projectSlug = project.slug;
    // General Settings Form
    const [isDeleteProjectOpen, setIsDeleteProjectOpen] = useState(false);
    const [deleteConfirm, setDeleteConfirm] = useState('');
    const generalForm = useForm({
        name: project.name,
        url: project.url || '',
        uptime_monitoring_enabled: project.uptime_monitoring_enabled ?? true,
        uptime_check_interval: project.uptime_check_interval || 60,
        retention_days: project.retention_days || 7,
        logo: null as File | null,
        _method: 'PATCH', // For file uploads with PATCH
    });

    // Cloudflare Form
    const cloudflareForm = useForm({
        api_token: '',
        zone_id: '',
    });

    const handleUpdateCloudflare = (e: React.FormEvent) => {
        e.preventDefault();
        cloudflareForm.patch(`/${teamSlug}/${projectSlug}/cloudflare`, {
            onSuccess: () => {
                cloudflareForm.reset();
                toast.success('Cloudflare settings updated');
            },
        });
    };

    const handleUpdateProject = (e: React.FormEvent) => {
        e.preventDefault();
        generalForm.post(`/${teamSlug}/${projectSlug}`, {
            forceFormData: true,
            onSuccess: () => toast.success('Project updated successfully'),
        });
    };

    const handleDeleteProject = () => {
        generalForm.delete(`/${teamSlug}/${projectSlug}`, {
            onSuccess: () => {
                setIsDeleteProjectOpen(false);
                toast.success('Project deleted');
            },
        });
    };

    // Threshold Dialog States
    const [isAddRouteOpen, setIsAddRouteOpen] = useState(false);
    const [isAddJobOpen, setIsAddJobOpen] = useState(false);
    const [isAddCommandOpen, setIsAddCommandOpen] = useState(false);
    const [isAddTaskOpen, setIsAddTaskOpen] = useState(false);
    const [isAddQueryOpen, setIsAddQueryOpen] = useState(false);

    return (
        <>
            {/* Thresholds */}
            <TabsContent value="thresholds" className="space-y-6">
                <Card className="border-border bg-card p-8 shadow-2xl">
                    <Badge className="mb-6 w-fit border-border bg-muted text-[9px] font-black tracking-widest text-muted-foreground uppercase">
                        Setting up thresholds
                    </Badge>
                    <h3 className="mb-2 text-xl font-black tracking-tight text-foreground">
                        Setting up thresholds
                    </h3>
                    <p className="max-w-2xl text-xs leading-relaxed text-muted-foreground">
                        Monitor application-wide performance by setting custom
                        response time thresholds. Events running longer than
                        your specified thresholds will trigger automatic issues
                        and notifications.
                    </p>
                </Card>

                {/* Routes Thresholds */}
                <Card className="border-border bg-card shadow-2xl">
                    <CardHeader>
                        <CardTitle className="text-lg font-bold text-foreground">
                            Routes
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {project.thresholds
                            ?.filter((t: any) => t.type === 'route')
                            .map((t: any) => (
                                <div
                                    key={t.id}
                                    className="flex items-center justify-between rounded-xl border border-border bg-muted/30 p-4"
                                >
                                    <div className="flex items-center gap-3">
                                        <Globe className="h-4 w-4 text-blue-400" />
                                        <div>
                                            <div className="text-sm font-bold text-foreground">
                                                {t.key}
                                            </div>
                                            <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Threshold: {t.value}ms
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-8 w-8 text-red-500 hover:bg-red-500/10"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    'Delete this threshold?',
                                                )
                                            ) {
                                                router.delete(
                                                    `/${teamSlug}/${projectSlug}/thresholds/${t.id}`,
                                                );
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            ))}
                        <Dialog
                            open={isAddRouteOpen}
                            onOpenChange={setIsAddRouteOpen}
                        >
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="w-full gap-2 border-dashed border-border py-8 text-muted-foreground transition-all hover:border-primary/50 hover:text-foreground"
                                >
                                    <Plus className="h-4 w-4" /> Add threshold
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="border-border bg-background text-foreground">
                                <DialogHeader>
                                    <DialogTitle>
                                        Add Route Threshold
                                    </DialogTitle>
                                </DialogHeader>
                                <ThresholdForm
                                    type="route"
                                    teamSlug={teamSlug}
                                    projectSlug={projectSlug}
                                    onSuccess={() => setIsAddRouteOpen(false)}
                                />
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>

                {/* Jobs Thresholds */}
                <Card className="border-border bg-card shadow-2xl">
                    <CardHeader className="flex flex-row items-center justify-between">
                        <CardTitle className="text-lg font-bold text-foreground">
                            Jobs
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {project.thresholds
                            ?.filter((t: any) => t.type === 'job')
                            .map((t: any) => (
                                <div
                                    key={t.id}
                                    className="flex items-center justify-between rounded-xl border border-border bg-muted/30 p-4"
                                >
                                    <div className="flex items-center gap-3">
                                        <Zap className="h-4 w-4 text-emerald-400" />
                                        <div>
                                            <div className="text-sm font-bold text-foreground">
                                                {t.key}
                                            </div>
                                            <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Threshold: {t.value}ms
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-8 w-8 text-red-500 hover:bg-red-500/10"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    'Delete this threshold?',
                                                )
                                            ) {
                                                router.delete(
                                                    `/${teamSlug}/${projectSlug}/thresholds/${t.id}`,
                                                );
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            ))}
                        <Dialog
                            open={isAddJobOpen}
                            onOpenChange={setIsAddJobOpen}
                        >
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="w-full gap-2 border-dashed border-border py-8 text-muted-foreground transition-all hover:border-primary/50 hover:text-foreground"
                                >
                                    <Plus className="h-4 w-4" /> Add threshold
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="border-border bg-background text-foreground">
                                <DialogHeader>
                                    <DialogTitle>Add Job Threshold</DialogTitle>
                                </DialogHeader>
                                <ThresholdForm
                                    type="job"
                                    teamSlug={teamSlug}
                                    projectSlug={projectSlug}
                                    onSuccess={() => setIsAddJobOpen(false)}
                                />
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>

                {/* Commands Thresholds */}
                <Card className="border-border bg-card shadow-2xl">
                    <CardHeader>
                        <CardTitle className="text-lg font-bold text-foreground">
                            Commands
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {project.thresholds
                            ?.filter((t: any) => t.type === 'command')
                            .map((t: any) => (
                                <div
                                    key={t.id}
                                    className="flex items-center justify-between rounded-xl border border-border bg-muted/30 p-4"
                                >
                                    <div className="flex items-center gap-3">
                                        <Terminal className="h-4 w-4 text-orange-400" />
                                        <div>
                                            <div className="text-sm font-bold text-foreground">
                                                {t.key}
                                            </div>
                                            <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Threshold: {t.value}ms
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-8 w-8 text-red-500 hover:bg-red-500/10"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    'Delete this threshold?',
                                                )
                                            ) {
                                                router.delete(
                                                    `/${teamSlug}/${projectSlug}/thresholds/${t.id}`,
                                                );
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            ))}
                        <Dialog
                            open={isAddCommandOpen}
                            onOpenChange={setIsAddCommandOpen}
                        >
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="w-full gap-2 border-dashed border-border py-8 text-muted-foreground transition-all hover:border-primary/50 hover:text-foreground"
                                >
                                    <Plus className="h-4 w-4" /> Add threshold
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="border-border bg-background text-foreground">
                                <DialogHeader>
                                    <DialogTitle>
                                        Add Command Threshold
                                    </DialogTitle>
                                </DialogHeader>
                                <ThresholdForm
                                    type="command"
                                    teamSlug={teamSlug}
                                    projectSlug={projectSlug}
                                    onSuccess={() => setIsAddCommandOpen(false)}
                                />
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>

                {/* Scheduled Tasks Thresholds */}
                <Card className="border-border bg-card shadow-2xl">
                    <CardHeader>
                        <CardTitle className="text-lg font-bold text-foreground">
                            Scheduled Tasks
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {project.thresholds
                            ?.filter((t: any) => t.type === 'scheduled-task')
                            .map((t: any) => (
                                <div
                                    key={t.id}
                                    className="flex items-center justify-between rounded-xl border border-border bg-muted/30 p-4"
                                >
                                    <div className="flex items-center gap-3">
                                        <Clock className="h-4 w-4 text-purple-400" />
                                        <div>
                                            <div className="text-sm font-bold text-foreground">
                                                {t.key}
                                            </div>
                                            <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Threshold: {t.value}ms
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-8 w-8 text-red-500 hover:bg-red-500/10"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    'Delete this threshold?',
                                                )
                                            ) {
                                                router.delete(
                                                    `/${teamSlug}/${projectSlug}/thresholds/${t.id}`,
                                                );
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            ))}
                        <Dialog
                            open={isAddTaskOpen}
                            onOpenChange={setIsAddTaskOpen}
                        >
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="w-full gap-2 border-dashed border-border py-8 text-muted-foreground transition-all hover:border-primary/50 hover:text-foreground"
                                >
                                    <Plus className="h-4 w-4" /> Add threshold
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="border-border bg-background text-foreground">
                                <DialogHeader>
                                    <DialogTitle>
                                        Add Task Threshold
                                    </DialogTitle>
                                </DialogHeader>
                                <ThresholdForm
                                    type="scheduled-task"
                                    teamSlug={teamSlug}
                                    projectSlug={projectSlug}
                                    onSuccess={() => setIsAddTaskOpen(false)}
                                />
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>

                {/* Queries Thresholds */}
                <Card className="border-border bg-card shadow-2xl">
                    <CardHeader>
                        <CardTitle className="text-lg font-bold text-foreground">
                            Database Queries
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {project.thresholds
                            ?.filter((t: any) => t.type === 'query')
                            .map((t: any) => (
                                <div
                                    key={t.id}
                                    className="flex items-center justify-between rounded-xl border border-border bg-muted/30 p-4"
                                >
                                    <div className="flex items-center gap-3">
                                        <Globe className="h-4 w-4 text-cyan-400" />
                                        <div>
                                            <div className="max-w-md truncate text-sm font-bold text-foreground">
                                                {t.key}
                                            </div>
                                            <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Threshold: {t.value}ms
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-8 w-8 text-red-500 hover:bg-red-500/10"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    'Delete this threshold?',
                                                )
                                            ) {
                                                router.delete(
                                                    `/${teamSlug}/${projectSlug}/thresholds/${t.id}`,
                                                );
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            ))}
                        <Dialog
                            open={isAddQueryOpen}
                            onOpenChange={setIsAddQueryOpen}
                        >
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="w-full gap-2 border-dashed border-border py-8 text-muted-foreground transition-all hover:border-primary/50 hover:text-foreground"
                                >
                                    <Plus className="h-4 w-4" /> Add threshold
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="border-border bg-background text-foreground">
                                <DialogHeader>
                                    <DialogTitle>
                                        Add Query Threshold
                                    </DialogTitle>
                                </DialogHeader>
                                <ThresholdForm
                                    type="query"
                                    teamSlug={teamSlug}
                                    projectSlug={projectSlug}
                                    onSuccess={() => setIsAddQueryOpen(false)}
                                />
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>
            </TabsContent>

            {/* API Keys */}

            {/* General Settings */}
            <TabsContent value="general">
                <div className="space-y-6">
                    <Card className="border-border bg-card shadow-2xl">
                        <CardHeader>
                            <CardTitle className="text-foreground">
                                General Information
                            </CardTitle>
                            <CardDescription>
                                Update your project details and icon.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={handleUpdateProject}
                                className="space-y-6"
                            >
                                <div className="flex flex-col gap-8 md:flex-row">
                                    {/* Logo Upload */}
                                    <div className="flex flex-col items-center gap-4">
                                        <div className="group relative">
                                            <div className="flex h-32 w-32 items-center justify-center overflow-hidden rounded-3xl border-2 border-dashed border-border bg-muted ring-primary ring-offset-background transition-all group-hover:ring-2">
                                                {project.logo_url ||
                                                generalForm.data.logo ? (
                                                    <img
                                                        src={
                                                            generalForm.data
                                                                .logo
                                                                ? URL.createObjectURL(
                                                                      generalForm
                                                                          .data
                                                                          .logo as any,
                                                                  )
                                                                : project.logo_url
                                                        }
                                                        className="h-full w-full object-cover"
                                                        alt="Project Logo"
                                                    />
                                                ) : (
                                                    <Zap className="h-12 w-12 text-muted-foreground/50" />
                                                )}
                                                <div
                                                    className="absolute inset-0 flex cursor-pointer items-center justify-center bg-black/60 opacity-0 transition-opacity group-hover:opacity-100"
                                                    onClick={() =>
                                                        document
                                                            .getElementById(
                                                                'logo-upload',
                                                            )
                                                            ?.click()
                                                    }
                                                >
                                                    <Plus className="h-8 w-8 text-white" />
                                                </div>
                                            </div>
                                            <input
                                                id="logo-upload"
                                                type="file"
                                                className="hidden"
                                                accept="image/*"
                                                onChange={(e) => {
                                                    const file =
                                                        e.target.files?.[0];

                                                    if (file) {
                                                        generalForm.setData(
                                                            'logo',
                                                            file,
                                                        );
                                                    }
                                                }}
                                            />
                                        </div>
                                        <p className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                            Project Icon
                                        </p>
                                        {generalForm.errors.logo && (
                                            <p className="text-[10px] font-bold text-red-500">
                                                {generalForm.errors.logo}
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex-1 space-y-4">
                                        <div className="space-y-2">
                                            <Label>Project Name</Label>
                                            <Input
                                                value={generalForm.data.name}
                                                onChange={(e) =>
                                                    generalForm.setData(
                                                        'name',
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-11 rounded-xl border-border bg-muted"
                                                placeholder="My Awesome App"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label>Project URL</Label>
                                            <Input
                                                value={generalForm.data.url}
                                                onChange={(e) =>
                                                    generalForm.setData(
                                                        'url',
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-11 rounded-xl border-border bg-muted"
                                                placeholder="https://example.com"
                                            />
                                        </div>
                                        <div className="flex items-center justify-between gap-4 rounded-xl border border-border bg-muted px-4 py-3">
                                            <Label>Uptime Monitoring</Label>
                                            <Switch
                                                checked={
                                                    generalForm.data
                                                        .uptime_monitoring_enabled
                                                }
                                                onCheckedChange={(checked) =>
                                                    generalForm.setData(
                                                        'uptime_monitoring_enabled',
                                                        checked,
                                                    )
                                                }
                                            />
                                        </div>
                                        {generalForm.data
                                            .uptime_monitoring_enabled && (
                                            <div className="space-y-2">
                                                <Label>
                                                    Uptime Check Interval
                                                </Label>
                                                <Select
                                                    value={String(
                                                        generalForm.data
                                                            .uptime_check_interval,
                                                    )}
                                                    onValueChange={(val) =>
                                                        generalForm.setData(
                                                            'uptime_check_interval',
                                                            parseInt(val),
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="h-11 rounded-xl border-border bg-muted">
                                                        <SelectValue placeholder="Select interval" />
                                                    </SelectTrigger>
                                                    <SelectContent className="border-border bg-popover">
                                                        <SelectItem value="30">
                                                            30 Seconds
                                                        </SelectItem>
                                                        <SelectItem value="60">
                                                            1 Minute (Default)
                                                        </SelectItem>
                                                        <SelectItem value="120">
                                                            2 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="180">
                                                            3 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="300">
                                                            5 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="600">
                                                            10 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="900">
                                                            15 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="1800">
                                                            30 Minutes
                                                        </SelectItem>
                                                        <SelectItem value="3600">
                                                            1 Hour
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                                    Frequency of availability
                                                    checks.
                                                </p>
                                            </div>
                                        )}

                                        <div className="space-y-2">
                                            <Label>Data Retention Period</Label>
                                            <Select
                                                value={String(
                                                    generalForm.data
                                                        .retention_days,
                                                )}
                                                onValueChange={(val) =>
                                                    generalForm.setData(
                                                        'retention_days',
                                                        parseInt(val),
                                                    )
                                                }
                                            >
                                                <SelectTrigger className="h-11 rounded-xl border-border bg-muted">
                                                    <SelectValue placeholder="Select retention period" />
                                                </SelectTrigger>
                                                <SelectContent className="border-border bg-popover">
                                                    <SelectItem value="1">
                                                        1 Day
                                                    </SelectItem>
                                                    <SelectItem value="3">
                                                        3 Days
                                                    </SelectItem>
                                                    <SelectItem value="7">
                                                        7 Days (Default)
                                                    </SelectItem>
                                                    <SelectItem value="14">
                                                        14 Days
                                                    </SelectItem>
                                                    <SelectItem value="30">
                                                        30 Days
                                                    </SelectItem>
                                                    <SelectItem value="60">
                                                        60 Days
                                                    </SelectItem>
                                                    <SelectItem value="90">
                                                        90 Days
                                                    </SelectItem>
                                                    <SelectItem value="0">
                                                        Never Delete (Not
                                                        Recommended)
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>
                                            <p className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                                Records older than this will be
                                                permanently deleted.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <div className="flex justify-end border-t border-border pt-4">
                                    <Button
                                        disabled={generalForm.processing}
                                        className="h-10 rounded-xl bg-primary px-8 text-[10px] font-black tracking-widest text-primary-foreground uppercase shadow-lg shadow-primary/20 transition-all hover:scale-105 active:scale-95"
                                    >
                                        {generalForm.processing ? (
                                            <Loader2 className="h-4 w-4 animate-spin" />
                                        ) : (
                                            'Save Changes'
                                        )}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <CloudPromotion placement="settings" />

                    {props.currentTeam?.role === 'owner' && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Danger Zone</CardTitle>
                                <CardDescription>
                                    Permanently delete this project and all its
                                    monitoring data. This action is
                                    irreversible.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <Dialog
                                    open={isDeleteProjectOpen}
                                    onOpenChange={setIsDeleteProjectOpen}
                                >
                                    <DialogTrigger asChild>
                                        <Button
                                            variant="destructive"
                                            className="h-10 rounded-xl bg-red-500/10 px-8 text-[10px] font-black tracking-widest text-red-500 uppercase transition-all hover:bg-red-500 hover:text-white"
                                        >
                                            Delete Project
                                        </Button>
                                    </DialogTrigger>
                                    <DialogContent className="border-border bg-background text-foreground">
                                        <DialogHeader>
                                            <DialogTitle className="flex items-center gap-2 text-red-500">
                                                <ShieldAlert className="h-5 w-5" />{' '}
                                                Delete Project?
                                            </DialogTitle>
                                            <DialogDescription className="pt-4 text-muted-foreground">
                                                This will permanently delete{' '}
                                                <span className="font-bold text-foreground">
                                                    "{project.name}"
                                                </span>{' '}
                                                and all its records, issues, and
                                                settings. Please type{' '}
                                                <span className="rounded bg-red-500/10 px-1 font-mono text-red-500">
                                                    {project.slug}
                                                </span>{' '}
                                                to confirm.
                                            </DialogDescription>
                                        </DialogHeader>
                                        <div className="space-y-4 py-4">
                                            <Input
                                                value={deleteConfirm}
                                                onChange={(e) =>
                                                    setDeleteConfirm(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={project.slug}
                                                className="border-red-500/20 bg-muted focus-visible:ring-red-500"
                                            />
                                            <Button
                                                variant="destructive"
                                                className="h-11 w-full text-[10px] font-black tracking-widest uppercase"
                                                disabled={
                                                    deleteConfirm !==
                                                    project.slug
                                                }
                                                onClick={handleDeleteProject}
                                            >
                                                Permanently Delete Project
                                            </Button>
                                        </div>
                                    </DialogContent>
                                </Dialog>
                            </CardContent>
                        </Card>
                    )}
                </div>
            </TabsContent>

            {/* API Keys */}
            <TabsContent value="api">
                <IngestKeys
                    key={project.id}
                    endpoint={`/${teamSlug}/${projectSlug}/ingest-keys`}
                    keys={ingest_keys}
                    legacy={legacy_key_active}
                />
            </TabsContent>

            {/* Cloudflare Settings */}
            <TabsContent value="cloudflare">
                <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
                    <Card className="overflow-hidden shadow-2xl lg:col-span-7">
                        <CardHeader>
                            <div className="flex items-center gap-3">
                                <div className="flex h-12 w-12 items-center justify-center rounded-2xl border border-primary/20 bg-primary/10 shadow-lg">
                                    <ShieldAlert className="h-7 w-7 text-primary" />
                                </div>
                                <div>
                                    <CardTitle className="text-lg font-black tracking-tight text-foreground">
                                        Cloudflare Integration
                                    </CardTitle>
                                    <CardDescription className="text-xs">
                                        Connect your zone to enable edge
                                        security metrics and rule management.
                                    </CardDescription>
                                </div>
                            </div>
                        </CardHeader>
                        <CardContent className="p-6">
                            <form
                                onSubmit={handleUpdateCloudflare}
                                className="space-y-8"
                            >
                                <div className="space-y-6">
                                    <div className="space-y-3">
                                        <Label
                                            htmlFor="api_token"
                                            className="text-[10px] font-black tracking-widest text-muted-foreground uppercase"
                                        >
                                            API Token
                                        </Label>
                                        <Input
                                            id="api_token"
                                            type="password"
                                            placeholder="Enter your Cloudflare API Token"
                                            className={`h-11 border-border bg-muted/50 font-mono text-xs focus:ring-primary/20 ${cloudflareForm.errors.api_token ? 'border-red-500 ring-1 ring-red-500/20' : ''}`}
                                            value={
                                                cloudflareForm.data.api_token
                                            }
                                            onChange={(e) =>
                                                cloudflareForm.setData(
                                                    'api_token',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        {cloudflareForm.errors.api_token && (
                                            <p className="animate-in text-[10px] font-bold text-red-500 fade-in slide-in-from-top-1">
                                                {
                                                    cloudflareForm.errors
                                                        .api_token
                                                }
                                            </p>
                                        )}

                                        <div className="space-y-3 rounded-xl border border-border bg-muted/30 p-4">
                                            <div className="flex items-center gap-2 text-[10px] font-black tracking-widest text-foreground uppercase">
                                                <Lock className="size-3 text-primary" />
                                                Required Token Permissions
                                            </div>
                                            <div className="grid grid-cols-1 gap-2">
                                                {[
                                                    {
                                                        p: 'Zone.Zone',
                                                        l: 'Read',
                                                        desc: 'Basic zone info',
                                                    },
                                                    {
                                                        p: 'Zone.Settings',
                                                        l: 'Edit',
                                                        desc: 'Attack mode & WAF',
                                                    },
                                                    {
                                                        p: 'Zone.Analytics',
                                                        l: 'Read',
                                                        desc: 'Traffic metrics',
                                                    },
                                                    {
                                                        p: 'Zone.Firewall Services',
                                                        l: 'Edit',
                                                        desc: 'IP & Firewall rules',
                                                    },
                                                ].map((perm, i) => (
                                                    <div
                                                        key={i}
                                                        className="flex flex-col gap-0.5 rounded-lg border border-border/50 bg-background/50 p-2"
                                                    >
                                                        <div className="flex items-center justify-between">
                                                            <code className="text-[9px] font-bold text-primary">
                                                                {perm.p}
                                                            </code>
                                                            <Badge
                                                                variant="outline"
                                                                className="h-3.5 bg-primary/5 px-1 text-[8px] font-black"
                                                            >
                                                                {perm.l}
                                                            </Badge>
                                                        </div>
                                                        <span className="text-[8px] font-medium text-muted-foreground">
                                                            {perm.desc}
                                                        </span>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    </div>

                                    <div className="space-y-3">
                                        <Label
                                            htmlFor="zone_id"
                                            className="text-[10px] font-black tracking-widest text-muted-foreground uppercase"
                                        >
                                            Zone ID
                                        </Label>
                                        <Input
                                            id="zone_id"
                                            placeholder="Enter your Cloudflare Zone ID"
                                            className={`h-11 border-border bg-muted/50 font-mono text-xs focus:ring-primary/20 ${cloudflareForm.errors.zone_id ? 'border-red-500 ring-1 ring-red-500/20' : ''}`}
                                            value={cloudflareForm.data.zone_id}
                                            onChange={(e) =>
                                                cloudflareForm.setData(
                                                    'zone_id',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        {cloudflareForm.errors.zone_id && (
                                            <p className="animate-in text-[10px] font-bold text-red-500 fade-in slide-in-from-top-1">
                                                {cloudflareForm.errors.zone_id}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div className="flex items-center justify-end border-t border-border/50 pt-6">
                                    <Button
                                        disabled={cloudflareForm.processing}
                                        className="h-11 rounded-xl px-8 text-xs font-black tracking-widest uppercase shadow-xl shadow-primary/10 transition-all hover:shadow-primary/20"
                                    >
                                        {cloudflareForm.processing ? (
                                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                        ) : (
                                            <Zap className="mr-2 size-3.5 fill-current" />
                                        )}
                                        Save Integration
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <Card className="lg:col-span-5">
                        <CardHeader>
                            <div className="flex items-center gap-2">
                                <div className="rounded-lg border border-primary/20 bg-primary/10 p-1.5 text-primary">
                                    <Info className="h-4 w-4" />
                                </div>
                                <h4 className="text-xs font-black tracking-wider text-foreground uppercase">
                                    Setup Instructions
                                </h4>
                            </div>
                        </CardHeader>
                        <CardContent className="p-6">
                            <div className="space-y-6">
                                <div className="space-y-4">
                                    {[
                                        {
                                            step: 1,
                                            text: (
                                                <>
                                                    Go to{' '}
                                                    <a
                                                        href="https://dash.cloudflare.com/profile/api-tokens"
                                                        target="_blank"
                                                        className="font-bold text-primary hover:underline"
                                                    >
                                                        Cloudflare API Tokens
                                                    </a>
                                                </>
                                            ),
                                        },
                                        {
                                            step: 2,
                                            text: 'Create a token using the "Edit Zone DNS" template or a custom one.',
                                        },
                                        {
                                            step: 3,
                                            text: 'Ensure you add all 4 permissions listed on the left.',
                                        },
                                        {
                                            step: 4,
                                            text: 'Select "All Zones" or your specific domain in Zone Resources.',
                                        },
                                    ].map((item, i) => (
                                        <div key={i} className="flex gap-4">
                                            <div className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border border-primary/20 bg-primary/10 text-[10px] font-black text-primary">
                                                {item.step}
                                            </div>
                                            <p className="pt-0.5 text-[11px] leading-relaxed font-medium text-muted-foreground">
                                                {item.text}
                                            </p>
                                        </div>
                                    ))}
                                </div>

                                <div className="rounded-xl border border-border bg-muted/30 p-4">
                                    <div className="mb-2 flex items-center gap-2">
                                        <AlertCircle className="size-3 text-primary" />
                                        <span className="text-[9px] font-black tracking-widest text-primary uppercase">
                                            Important Note
                                        </span>
                                    </div>
                                    <p className="text-[10px] leading-relaxed text-muted-foreground">
                                        Laraowl requires <strong>Global</strong>{' '}
                                        or <strong>Specific Zone</strong>{' '}
                                        access. If the connection fails, verify
                                        that your token hasn't expired and the
                                        Zone ID matches exactly.
                                    </p>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </TabsContent>
        </>
    );
}

function ThresholdForm({
    type,
    teamSlug,
    projectSlug,
    onSuccess,
}: {
    type: string;
    teamSlug: string;
    projectSlug: string;
    onSuccess?: () => void;
}) {
    const form = useForm({
        type: type,
        key: '',
        value: 500,
    });

    const getLabel = () => {
        switch (type) {
            case 'route':
                return 'Route Path';
            case 'job':
                return 'Job Class';
            case 'command':
                return 'Command Name';
            case 'scheduled-task':
                return 'Task Command';
            case 'query':
                return 'SQL Query Fragment';
            default:
                return 'Key';
        }
    };

    const getPlaceholder = () => {
        switch (type) {
            case 'route':
                return '/api/v1/users';
            case 'job':
                return 'App\\Jobs\\ProcessData';
            case 'command':
                return 'mail:send';
            case 'scheduled-task':
                return 'telescope:prune';
            case 'query':
                return 'SELECT * FROM users...';
            default:
                return 'Search key...';
        }
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/${teamSlug}/${projectSlug}/thresholds`, {
            onSuccess: () => {
                form.reset();
                toast.success('Threshold added');

                if (onSuccess) {
                    onSuccess();
                }
            },
        });
    };

    return (
        <form onSubmit={submit} className="space-y-4 py-4">
            <div className="space-y-2">
                <Label>{getLabel()}</Label>
                <Input
                    value={form.data.key}
                    onChange={(e) => form.setData('key', e.target.value)}
                    placeholder={getPlaceholder()}
                    className="border-border bg-muted"
                    required
                />
            </div>
            <div className="space-y-2">
                <Label>Threshold (ms)</Label>
                <Input
                    type="number"
                    value={form.data.value}
                    onChange={(e) =>
                        form.setData('value', parseInt(e.target.value))
                    }
                    className="border-border bg-muted"
                    required
                />
            </div>
            <Button
                disabled={form.processing}
                className="h-10 w-full bg-primary text-[10px] font-black tracking-widest text-primary-foreground uppercase"
            >
                {form.processing ? (
                    <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                    'Create Threshold'
                )}
            </Button>
        </form>
    );
}

ProjectSettings.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[{ title: 'Project Settings', href: '#' }]}
    />
);
