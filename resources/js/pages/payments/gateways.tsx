import { Head, router, useForm, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Gateway = {
    provider: string;
    enabled: boolean;
    mode: string;
    publicKey: string | null;
    maskedSecretKey: string | null;
    hasSecretKey: boolean;
    isDefault?: boolean;
    minAmount?: string | null;
    maxAmount?: string | null;
    feePassThrough?: boolean;
    feePct?: string | null;
};

type Props = {
    gateways: Gateway[];
    canManage: boolean;
    webhookUrls: Record<string, string>;
    reachability?: Record<string, boolean>;
};

function GatewayCard({
    provider,
    initial,
    canManage,
    webhookUrl,
    slug,
    reachable,
}: {
    provider: string;
    initial?: Gateway;
    canManage: boolean;
    webhookUrl?: string;
    slug: string;
    reachable?: boolean;
}) {
    const form = useForm({
        enabled: initial?.enabled ?? false,
        mode: initial?.mode ?? 'test',
        public_key: initial?.publicKey ?? '',
        secret_key: '',
        webhook_secret: '',
        is_default: initial?.isDefault ?? false,
        min_amount: initial?.minAmount ?? '',
        max_amount: initial?.maxAmount ?? '',
        fee_pass_through: initial?.feePassThrough ?? false,
        fee_pct: initial?.feePct ?? '',
    });

    return (
        <form
            className="space-y-3 rounded-lg border bg-card p-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.patch(`/${slug}/payments/gateways/${provider}`);
            }}
        >
            <div className="flex items-center gap-2">
                <h2 className="font-medium capitalize">{provider}</h2>
                {initial?.isDefault ? (
                    <span className="rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-primary-foreground">
                        Default
                    </span>
                ) : null}
                {reachable !== undefined ? (
                    <span className="text-xs text-muted-foreground">
                        {provider === 'flutterwave'
                            ? 'api.flutterwave.com'
                            : 'api.paystack.co'}
                        : {reachable ? 'reachable' : 'NOT reachable'}
                    </span>
                ) : null}
            </div>
            {webhookUrl ? (
                <p className="text-xs break-all text-muted-foreground">
                    Webhook URL: {webhookUrl}
                </p>
            ) : null}
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={form.data.enabled}
                    disabled={!canManage}
                    onChange={(e) => form.setData('enabled', e.target.checked)}
                />
                Enabled
            </label>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={form.data.is_default}
                    disabled={!canManage}
                    onChange={(e) =>
                        form.setData('is_default', e.target.checked)
                    }
                />
                Default gateway (pre-selected on the portal)
            </label>
            <div>
                <Label>Mode</Label>
                <select
                    className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                    value={form.data.mode}
                    disabled={!canManage}
                    onChange={(e) => form.setData('mode', e.target.value)}
                >
                    <option value="test">Test</option>
                    <option value="live">Live</option>
                </select>
            </div>
            <div>
                <Label>Public key</Label>
                <Input
                    value={form.data.public_key}
                    disabled={!canManage}
                    onChange={(e) => form.setData('public_key', e.target.value)}
                />
            </div>
            <div>
                <Label>
                    Secret key{' '}
                    {initial?.hasSecretKey
                        ? `(${initial.maskedSecretKey}) — leave blank to keep`
                        : ''}
                </Label>
                <Input
                    type="password"
                    autoComplete="new-password"
                    value={form.data.secret_key}
                    disabled={!canManage}
                    onChange={(e) => form.setData('secret_key', e.target.value)}
                />
                <InputError message={form.errors.secret_key} />
            </div>
            <div className="grid grid-cols-2 gap-2">
                <div>
                    <Label>
                        Min amount{' '}
                        <span className="font-normal text-muted-foreground">
                            (blank = none)
                        </span>
                    </Label>
                    <Input
                        type="number"
                        step="0.01"
                        min={0}
                        value={form.data.min_amount}
                        disabled={!canManage}
                        onChange={(e) =>
                            form.setData('min_amount', e.target.value)
                        }
                    />
                    <InputError message={form.errors.min_amount} />
                </div>
                <div>
                    <Label>
                        Max amount{' '}
                        <span className="font-normal text-muted-foreground">
                            (blank = none)
                        </span>
                    </Label>
                    <Input
                        type="number"
                        step="0.01"
                        min={0}
                        value={form.data.max_amount}
                        disabled={!canManage}
                        onChange={(e) =>
                            form.setData('max_amount', e.target.value)
                        }
                    />
                    <InputError message={form.errors.max_amount} />
                </div>
            </div>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={form.data.fee_pass_through}
                    disabled={!canManage}
                    onChange={(e) =>
                        form.setData('fee_pass_through', e.target.checked)
                    }
                />
                Pass the service fee to the customer
            </label>
            {form.data.fee_pass_through ? (
                <div>
                    <Label>Fee (% of order total)</Label>
                    <Input
                        type="number"
                        step="0.01"
                        min={0}
                        max={100}
                        value={form.data.fee_pct}
                        disabled={!canManage}
                        onChange={(e) =>
                            form.setData('fee_pct', e.target.value)
                        }
                    />
                    <InputError message={form.errors.fee_pct} />
                </div>
            ) : null}
            <div>
                <Label>Webhook secret / hash</Label>
                <Input
                    type="password"
                    autoComplete="new-password"
                    value={form.data.webhook_secret}
                    disabled={!canManage}
                    onChange={(e) =>
                        form.setData('webhook_secret', e.target.value)
                    }
                />
            </div>
            {canManage ? (
                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        Save
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() =>
                            router.post(
                                `/${slug}/payments/gateways/${provider}/test`,
                            )
                        }
                    >
                        Test connection
                    </Button>
                </div>
            ) : null}
        </form>
    );
}

export default function Gateways({
    gateways,
    canManage,
    webhookUrls,
    reachability,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const byProvider = (provider: string) =>
        gateways.find((gateway) => gateway.provider === provider);

    const flash = page.props as {
        flash?: {
            success?: string;
            toast?: { type: string; message: string };
        };
        errors?: { gateway?: string; secret_key?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : flash.errors?.gateway;

    return (
        <>
            <Head title="Payment gateways" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Payment gateways"
                    description="Per-tenant Paystack / Flutterwave keys. Secrets are encrypted at rest and masked here."
                />
                {statusError ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Failed:</strong> {statusError}
                    </div>
                ) : statusMessage ? (
                    <div
                        role="status"
                        className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm text-green-700 dark:text-green-300"
                    >
                        <strong>Success:</strong> {statusMessage}
                    </div>
                ) : null}
                <div className="grid gap-4 md:grid-cols-2">
                    <GatewayCard
                        provider="paystack"
                        initial={byProvider('paystack')}
                        canManage={canManage}
                        webhookUrl={webhookUrls.paystack}
                        slug={slug}
                        reachable={reachability?.paystack}
                    />
                    <GatewayCard
                        provider="flutterwave"
                        initial={byProvider('flutterwave')}
                        canManage={canManage}
                        webhookUrl={webhookUrls.flutterwave}
                        slug={slug}
                        reachable={reachability?.flutterwave}
                    />
                </div>
            </div>
        </>
    );
}
