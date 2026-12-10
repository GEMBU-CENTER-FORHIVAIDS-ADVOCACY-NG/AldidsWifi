import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    BarChart3,
    Check,
    CreditCard,
    Handshake,
    Printer,
    Router,
    Server,
    ShieldCheck,
    ShoppingCart,
    Ticket,
    Wifi,
} from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Button } from '@/components/ui/button';
import { dashboard, login, register } from '@/routes';

const FEATURES = [
    {
        icon: Router,
        title: 'Router auto-config & sync',
        text: 'Connect once: bootstrap snippet, driver auto-detect (RouterOS v7 REST or v6 binary API), read-only scan, dry-run diff, snapshot-backed apply — plus drift detection, repair and rollback.',
    },
    {
        icon: Wifi,
        title: 'Captive portal & tickets',
        text: 'Tenant-branded portal with plan advert, voucher login, ticket status and recovery. Signed portal tokens stop cross-tenant abuse; MAC binding keeps a ticket on its first device.',
    },
    {
        icon: ShoppingCart,
        title: 'Offline POS',
        text: 'Cash, bank transfer and POS terminal sales with change due, split payments, discounts, shifts, voids and a printable Z-report. Works with zero internet.',
    },
    {
        icon: CreditCard,
        title: 'Online payments',
        text: 'Paystack and Flutterwave per tenant — redirect checkout, server-side verification, polling reconciliation and signed webhooks. Customers pay the fee or you absorb it: your settings.',
    },
    {
        icon: Printer,
        title: 'Printing that sells itself',
        text: 'A4 card grids, 58/80 mm thermal slips, receipt + ticket combos, queued large-batch PDFs and direct ESC/POS printing — with a template editor, live preview and your logo.',
    },
    {
        icon: Handshake,
        title: 'Resellers & wallets',
        text: 'Agents buy from a prepaid wallet at their discount, with credit limits, topups, payouts and printable statements — all inside the same sales ledger.',
    },
    {
        icon: BarChart3,
        title: 'Reports & audit',
        text: 'Gross vs net by method, plan, cashier and reseller; shift reconciliation; voucher inventory and usage; a full audit trail with CSV/PDF/XLSX export and saved presets.',
    },
    {
        icon: ShieldCheck,
        title: 'Multi-tenant & safe by design',
        text: 'One install serves many businesses, each isolated to its own router, plans, vouchers, gateways and staff roles. Encrypted secrets, per-router lockout protection with auto-rollback, and daily backups included.',
    },
];

const STEPS = [
    {
        title: 'Connect your MikroTik',
        text: 'Paste the generated bootstrap snippet (least-privilege app-api user), test the connection — v6 or v7 is auto-detected — then scan. Existing setups are adopted by import, never overwritten.',
    },
    {
        title: 'Configure & create tickets',
        text: 'Dry-run the managed config, review the diff, apply. Create priced plans, generate voucher batches, and design cards in the template editor with live preview.',
    },
    {
        title: 'Sell everywhere, offline-first',
        text: 'Customers buy on the portal or from your cashier; resellers sell from their wallet. Everything reconciles into one ledger — even with the internet down.',
    },
];

function QrPattern() {
    const cells = [];
    const isFinder = (x: number, y: number) => {
        const corners = [
            [0, 0],
            [14, 0],
            [0, 14],
        ];
        return corners.some(
            ([cx, cy]) => x >= cx && x < cx + 7 && y >= cy && y < cy + 7,
        );
    };
    const finderFilled = (x: number, y: number) => {
        const fx = x % 7;
        const fy = y % 7;
        return (
            fx === 0 ||
            fx === 6 ||
            fy === 0 ||
            fy === 6 ||
            (fx >= 2 && fx <= 4 && fy >= 2 && fy <= 4)
        );
    };

    for (let y = 0; y < 21; y++) {
        for (let x = 0; x < 21; x++) {
            const filled = isFinder(x, y)
                ? finderFilled(
                      x % 7 === 0 && x >= 14 ? x - 14 : x,
                      y % 7 === 0 && y >= 14 ? y - 14 : y,
                  )
                : (x * 31 + y * 17 + x * y) % 7 < 3;
            cells.push(
                <span
                    key={`${x}-${y}`}
                    className={filled ? 'bg-foreground' : 'bg-transparent'}
                />,
            );
        }
    }

    return (
        <div
            className="grid size-28 shrink-0 grid-cols-[repeat(21,1fr)] gap-px bg-background p-1.5"
            aria-hidden="true"
        >
            {cells}
        </div>
    );
}

export default function Welcome() {
    const { auth, currentTeam } = usePage().props;
    const dashboardUrl = currentTeam ? dashboard(currentTeam.slug) : '/';
    const primaryHref = auth.user ? dashboardUrl : register();
    const primaryLabel = auth.user ? 'Open dashboard' : 'Get started';

    return (
        <>
            <Head title="AldidsWifi — MikroTik hotspot management" />
            <div className="min-h-screen bg-background text-foreground">
                {/* Nav */}
                <header className="sticky top-0 z-40 border-b bg-background">
                    <div className="mx-auto flex h-16 max-w-6xl items-center justify-between px-4 sm:px-6">
                        <Link href="/" className="flex items-center gap-2.5">
                            <span className="flex aspect-square size-9 items-center justify-center rounded-md bg-primary text-primary-foreground">
                                <AppLogoIcon className="size-5 fill-current text-white dark:text-black" />
                            </span>
                            <span className="text-lg font-semibold tracking-tight">
                                Aldids<span className="text-primary">Wifi</span>
                            </span>
                        </Link>
                        <nav className="hidden items-center gap-6 text-sm font-medium md:flex">
                            <a href="#features" className="hover:text-primary">
                                Features
                            </a>
                            <a
                                href="#how-it-works"
                                className="hover:text-primary"
                            >
                                How it works
                            </a>
                            <a
                                href="#deployment"
                                className="hover:text-primary"
                            >
                                Deployment
                            </a>
                        </nav>
                        <div className="flex items-center gap-2">
                            {auth.user ? (
                                <Button asChild>
                                    <Link href={dashboardUrl}>Dashboard</Link>
                                </Button>
                            ) : (
                                <>
                                    <Button variant="ghost" asChild>
                                        <Link href={login()}>Log in</Link>
                                    </Button>
                                    <Button asChild>
                                        <Link href={register()}>Register</Link>
                                    </Button>
                                </>
                            )}
                        </div>
                    </div>
                </header>

                {/* Hero */}
                <section className="border-b">
                    <div className="mx-auto grid max-w-6xl gap-12 px-4 py-16 sm:px-6 lg:grid-cols-2 lg:py-24">
                        <div className="flex flex-col justify-center">
                            <span className="mb-5 inline-flex w-fit items-center gap-2 rounded-full border bg-card px-3 py-1 text-xs font-medium">
                                <span className="size-2 rounded-full bg-primary" />
                                Self-hosted for MikroTik hotspots
                            </span>
                            <h1 className="text-4xl font-semibold tracking-tight text-balance sm:text-5xl">
                                Sell Wi-Fi tickets. Run the whole hotspot from
                                one panel.
                            </h1>
                            <p className="mt-5 max-w-xl text-lg text-muted-foreground">
                                AldidsWifi turns a MikroTik router into a ticket
                                business: captive portal, vouchers, cash &amp;
                                online payments, resellers and reports —
                                multi-tenant, offline-capable, and running on
                                your own LAN server.
                            </p>
                            <div className="mt-8 flex flex-wrap gap-3">
                                <Button size="lg" asChild>
                                    <Link href={primaryHref}>
                                        {primaryLabel}
                                        <ArrowRight className="size-4" />
                                    </Link>
                                </Button>
                                <Button size="lg" variant="outline" asChild>
                                    <a href="#how-it-works">See how it works</a>
                                </Button>
                            </div>
                            <ul className="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-muted-foreground">
                                {[
                                    'RouterOS v6 & v7',
                                    'Paystack + Flutterwave',
                                    'Works fully offline',
                                ].map((item) => (
                                    <li
                                        key={item}
                                        className="flex items-center gap-1.5"
                                    >
                                        <Check className="size-4 text-primary" />
                                        {item}
                                    </li>
                                ))}
                            </ul>
                        </div>

                        {/* Product mock */}
                        <div className="corner-frame relative rounded-lg border bg-card p-5 shadow-sm">
                            <div className="flex items-center justify-between">
                                <span className="text-sm font-medium">
                                    Today’s sales
                                </span>
                                <span className="rounded-full bg-primary px-2.5 py-0.5 text-xs font-medium text-primary-foreground">
                                    Router online
                                </span>
                            </div>
                            <div className="mt-4 grid grid-cols-3 gap-3">
                                {[
                                    ['Gross', 'NGN 42,500'],
                                    ['Tickets', '86'],
                                    ['Active now', '23'],
                                ].map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="rounded-md border bg-background p-3"
                                    >
                                        <p className="text-xs text-muted-foreground">
                                            {label}
                                        </p>
                                        <p className="mt-1 text-lg font-semibold">
                                            {value}
                                        </p>
                                    </div>
                                ))}
                            </div>
                            <div className="mt-4 flex items-center gap-4 rounded-md border border-dashed bg-background p-4">
                                <QrPattern />
                                <div className="min-w-0">
                                    <p className="font-semibold">
                                        ALPHA Network
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        1GB Plan · NGN 500.00
                                    </p>
                                    <p className="mt-2 font-mono text-xl font-bold tracking-wider">
                                        K7X2P9Q4TA
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        Scan to connect · valid 30 days
                                    </p>
                                </div>
                            </div>
                            <div className="mt-4 space-y-2 text-sm">
                                {[
                                    ['POS · Cash', 'NGN 18,000'],
                                    ['Portal · Paystack', 'NGN 16,500'],
                                    ['Reseller wallet', 'NGN 8,000'],
                                ].map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="flex items-center justify-between border-b pb-2 last:border-0 last:pb-0"
                                    >
                                        <span className="text-muted-foreground">
                                            {label}
                                        </span>
                                        <span className="font-medium">
                                            {value}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </section>

                {/* Features */}
                <section id="features" className="border-b">
                    <div className="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:py-20">
                        <h2 className="text-3xl font-semibold tracking-tight">
                            Everything between the router and the revenue
                        </h2>
                        <p className="mt-3 max-w-2xl text-muted-foreground">
                            One install serves many businesses safely apart —
                            each tenant with its own router, plans, vouchers,
                            gateways, staff and branding.
                        </p>
                        <div className="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {FEATURES.map((feature) => (
                                <div
                                    key={feature.title}
                                    className="corner-frame rounded-lg border bg-card p-5"
                                >
                                    <feature.icon className="size-6 text-primary" />
                                    <h3 className="mt-3 font-medium">
                                        {feature.title}
                                    </h3>
                                    <p className="mt-2 text-sm leading-relaxed text-muted-foreground">
                                        {feature.text}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* How it works */}
                <section id="how-it-works" className="border-b bg-card">
                    <div className="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:py-20">
                        <h2 className="text-3xl font-semibold tracking-tight">
                            From box to selling tickets in an afternoon
                        </h2>
                        <div className="mt-10 grid gap-4 md:grid-cols-3">
                            {STEPS.map((step, index) => (
                                <div
                                    key={step.title}
                                    className="rounded-lg border bg-background p-5"
                                >
                                    <span className="flex size-8 items-center justify-center rounded-md bg-primary text-sm font-bold text-primary-foreground">
                                        {index + 1}
                                    </span>
                                    <h3 className="mt-3 font-medium">
                                        {step.title}
                                    </h3>
                                    <p className="mt-2 text-sm leading-relaxed text-muted-foreground">
                                        {step.text}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* Deployment */}
                <section id="deployment" className="border-b">
                    <div className="mx-auto grid max-w-6xl gap-8 px-4 py-16 sm:px-6 lg:grid-cols-2 lg:py-20">
                        <div>
                            <span className="inline-flex items-center gap-2 rounded-full border bg-card px-3 py-1 text-xs font-medium">
                                <Server className="size-3.5 text-primary" />
                                Self-hosted on your LAN
                            </span>
                            <h2 className="mt-4 text-3xl font-semibold tracking-tight">
                                Your server. Your data. No cloud required.
                            </h2>
                            <p className="mt-3 max-w-xl text-muted-foreground">
                                AldidsWifi runs on a small server or Raspberry
                                Pi on the same network as your routers. Cash
                                sales and voucher logins keep working with the
                                internet down; only online checkout needs
                                connectivity.
                            </p>
                            <ul className="mt-6 space-y-2.5 text-sm">
                                {[
                                    'Docker Compose: nginx, PHP-FPM, MySQL, Redis, queue worker and scheduler in one command',
                                    'Or bare metal on Ubuntu/Debian with systemd units',
                                    'First-run installer creates the platform admin and settings',
                                    'Daily database + router-config backups, log pruning, one-command updates',
                                ].map((item) => (
                                    <li key={item} className="flex gap-2">
                                        <Check className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <span>{item}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="corner-frame rounded-lg border bg-card p-5">
                            <p className="font-medium">
                                Supports the hardware you already own
                            </p>
                            <div className="mt-4 flex flex-wrap gap-2">
                                {[
                                    'MikroTik RB-series',
                                    'RouterOS 6.49 (binary API)',
                                    'RouterOS v7 (REST)',
                                    'CHR',
                                    '58 / 80 mm thermal printers',
                                    'A4 printers',
                                    'ESC/POS network printers',
                                    'Paystack',
                                    'Flutterwave',
                                ].map((chip) => (
                                    <span
                                        key={chip}
                                        className="rounded-full border bg-background px-3 py-1 text-xs font-medium"
                                    >
                                        {chip}
                                    </span>
                                ))}
                            </div>
                            <div className="mt-5 flex items-start gap-3 rounded-md border bg-background p-4 text-sm">
                                <Ticket className="mt-0.5 size-5 shrink-0 text-primary" />
                                <p className="text-muted-foreground">
                                    Existing hotspot setups are{' '}
                                    <span className="font-medium text-foreground">
                                        adopted, not overwritten
                                    </span>{' '}
                                    — import current profiles and users, fill
                                    the gaps with a dry-run apply, and keep
                                    selling the same day.
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                {/* CTA */}
                <section className="bg-primary text-primary-foreground">
                    <div className="mx-auto flex max-w-6xl flex-col items-start justify-between gap-6 px-4 py-14 sm:px-6 md:flex-row md:items-center">
                        <div>
                            <h2 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                                Run your hotspot business from one LAN server.
                            </h2>
                            <p className="mt-2 max-w-xl text-primary-foreground/80">
                                Connect a MikroTik, print your first vouchers,
                                and take your first cash sale in minutes.
                            </p>
                        </div>
                        <Button
                            size="lg"
                            variant="secondary"
                            className="shrink-0"
                            asChild
                        >
                            <Link href={primaryHref}>
                                {primaryLabel}
                                <ArrowRight className="size-4" />
                            </Link>
                        </Button>
                    </div>
                </section>

                {/* Footer */}
                <footer className="bg-card">
                    <div className="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-4 py-8 text-sm text-muted-foreground sm:px-6 md:flex-row">
                        <span className="flex items-center gap-2">
                            <span className="flex aspect-square size-6 items-center justify-center rounded bg-primary text-primary-foreground">
                                <AppLogoIcon className="size-3.5 fill-current text-white dark:text-black" />
                            </span>
                            <span className="font-medium text-foreground">
                                AldidsWifi
                            </span>
                            <span>
                                · Built for RouterOS v6 &amp; v7 · Self-hosted
                            </span>
                        </span>
                        <nav className="flex gap-5">
                            <a href="#features" className="hover:text-primary">
                                Features
                            </a>
                            <a
                                href="#deployment"
                                className="hover:text-primary"
                            >
                                Deployment
                            </a>
                            {auth.user ? (
                                <Link
                                    href={dashboardUrl}
                                    className="hover:text-primary"
                                >
                                    Dashboard
                                </Link>
                            ) : (
                                <Link
                                    href={login()}
                                    className="hover:text-primary"
                                >
                                    Log in
                                </Link>
                            )}
                        </nav>
                    </div>
                </footer>
            </div>
        </>
    );
}
