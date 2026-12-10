import { Link, usePage } from '@inertiajs/react';
import {
    ContactRound,
    Handshake,
    LayoutGrid,
    LayoutTemplate,
    Router,
    ShoppingCart,
    Ticket,
    Tags,
    BarChart3,
    CreditCard,
    Receipt,
    ScrollText,
    Users,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { TeamSwitcher } from '@/components/team-switcher';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const page = usePage();
    const dashboardUrl = page.props.currentTeam
        ? dashboard(page.props.currentTeam.slug)
        : '/';

    const slug = page.props.currentTeam?.slug;
    const base = slug ? `/${slug}` : '/';

    const mainNavItems: NavItem[] = [
        {
            title: 'Dashboard',
            href: dashboardUrl,
            icon: LayoutGrid,
        },
        ...(slug
            ? [
                  { title: 'POS', href: `${base}/pos`, icon: ShoppingCart },
                  { title: 'Plans', href: `${base}/plans`, icon: Tags },
                  { title: 'Vouchers', href: `${base}/vouchers`, icon: Ticket },
                  ...(page.props.currentTeam?.role === 'owner' ||
                  page.props.currentTeam?.role === 'admin'
                      ? [
                            {
                                title: 'Customers',
                                href: `${base}/customers`,
                                icon: ContactRound,
                            },
                            {
                                title: 'Print templates',
                                href: `${base}/print-templates`,
                                icon: LayoutTemplate,
                            },
                        ]
                      : []),
                  { title: 'Router', href: `${base}/router`, icon: Router },
                  {
                      title: 'Transactions',
                      href: `${base}/payments`,
                      icon: Receipt,
                  },
                  {
                      title: 'Gateways',
                      href: `${base}/payments/gateways`,
                      icon: CreditCard,
                  },
                  ...(page.props.currentTeam?.role === 'reseller'
                      ? [
                            {
                                title: 'My reseller account',
                                href: `${base}/reseller`,
                                icon: Users,
                            },
                        ]
                      : [
                            {
                                title: 'Resellers',
                                href: `${base}/resellers`,
                                icon: Handshake,
                            },
                        ]),
              ]
            : []),
        ...(page.props.auth?.user?.is_platform_admin
            ? [
                  {
                      title: 'Platform',
                      href: '/platform/tenants',
                      icon: LayoutGrid,
                  },
              ]
            : []),
    ];

    const footerNavItems: NavItem[] =
        slug &&
        (page.props.currentTeam?.role === 'owner' ||
            page.props.currentTeam?.role === 'admin' ||
            page.props.currentTeam?.role === 'viewer')
            ? [
                  {
                      title: 'Reports',
                      href: `${base}/reports`,
                      icon: BarChart3,
                  },
                  {
                      title: 'Audit log',
                      href: `${base}/audit-log`,
                      icon: ScrollText,
                  },
              ]
            : [];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboardUrl} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <TeamSwitcher />
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
