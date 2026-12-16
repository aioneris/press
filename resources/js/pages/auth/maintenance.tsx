import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { Head } from '@inertiajs/react';
import { LoaderCircle, Wrench } from 'lucide-react';
import { useState } from 'react';

/** Every page while maintenance mode is on; the message bar above says why. Staff sign in through /admin. */
export default function Maintenance({ message }: { message?: string | null }) {
    const [loading, setLoading] = useState(false);

    return (
        <AuthLayout title="We'll be back soon" description={message ?? "We're doing some maintenance. Please check back shortly."}>
            <Head title="Down for maintenance" />

            <div className="flex flex-col items-center gap-6 text-center">
                <Wrench className="text-muted-foreground size-10" aria-hidden="true" />
                <Button
                    className="w-full"
                    onClick={() => {
                        setLoading(true);
                        window.location.reload();
                    }}
                    disabled={loading}
                >
                    {loading && <LoaderCircle className="size-4 animate-spin" />}
                    Try again
                </Button>
            </div>
        </AuthLayout>
    );
}
