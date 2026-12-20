import AppLogoIcon from '@/components/app-logo-icon';
import { MaintenanceBar } from '@/components/maintenance-bar';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

/**
 * Sign-in, registration and other account pages, in the website's look:
 * the theme's background with soft primary and accent glows, the logo and
 * site name, and a bordered card.
 */
export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    const { site } = usePage<SharedData>().props;

    return (
        <div className="bg-background relative isolate flex min-h-svh flex-col overflow-hidden">
            <MaintenanceBar />
            <main className="flex flex-1 flex-col items-center justify-center p-4 md:p-6">
                <div
                    aria-hidden="true"
                    className="bg-site-primary/15 pointer-events-none absolute -top-40 -left-32 -z-10 size-[34rem] rounded-full blur-3xl"
                />
                <div
                    aria-hidden="true"
                    className="bg-site-accent/20 pointer-events-none absolute -right-40 -bottom-48 -z-10 size-[30rem] rounded-full blur-3xl"
                />

                <div className="w-full max-w-md">
                    <div className="flex flex-col gap-4">
                        <Link
                            href={route('home')}
                            className="focus-visible:ring-ring mx-auto flex items-center gap-2.5 rounded-lg focus-visible:ring-2 focus-visible:outline-none"
                        >
                            <AppLogoIcon className="size-8 object-contain" alt="" />
                            <span className="font-site-heading text-lg font-bold tracking-tight">{site.name}</span>
                        </Link>

                        <div className="bg-card border-border rounded-2xl border p-6 shadow-xl shadow-slate-900/5 sm:px-8 sm:py-7">
                            <div className="mb-5 space-y-1 text-center">
                                <h1 className="font-site-heading text-2xl font-bold tracking-tight">{title}</h1>
                                {description && <p className="text-muted-foreground text-sm">{description}</p>}
                            </div>
                            {children}
                        </div>
                    </div>
                </div>
            </main>
        </div>
    );
}
