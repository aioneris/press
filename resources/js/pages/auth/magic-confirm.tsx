// Components
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';

export default function MagicConfirm({ email, code }: { email: string; code: string }) {
    const { data, setData, post, processing, errors } = useForm({
        email,
        code,
        remember: false,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        post(route('magic.confirm'));
    };

    return (
        <AuthLayout title="Confirm it is you" description="Sign in to this account?">
            <Head title="Confirm it is you" />

            <div className="space-y-6">
                <form onSubmit={submit}>
                    <p className="text-muted-foreground text-sm">
                        Signing in as <span className="text-foreground font-medium">{data.email}</span>.
                    </p>

                    <InputError message={errors.code || errors.email} className="mt-2" />

                    <div className="mt-4 flex items-center gap-3">
                        <Checkbox id="keep" checked={data.remember} onCheckedChange={(checked) => setData('remember', checked === true)} />
                        <Label htmlFor="keep">Keep me signed in on this device</Label>
                    </div>

                    <div className="my-6 flex items-center justify-start">
                        <Button className="w-full" disabled={processing}>
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Sign in
                        </Button>
                    </div>
                </form>

                <div className="text-muted-foreground space-x-1 text-center text-sm">
                    <span>Not you?</span>
                    <TextLink href={route('login')}>Go back</TextLink>
                </div>
            </div>
        </AuthLayout>
    );
}
