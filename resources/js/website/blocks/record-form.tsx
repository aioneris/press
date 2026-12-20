import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AppForm, Hint, Notice } from '../app-form';
import { BlockHeading, BlockShell } from '../block-shell';
import type { BlockProps } from './types';

/** Add something to a collection: an application, a booking, a job. */
export default function RecordFormBlock({ block, nested }: BlockProps<'record_form'>) {
    const { heading, intro, notice, form } = block.data;
    const { appNotice } = usePage<SharedData>().props;
    // A new form, with a new token, after each one sent.
    const [sent, setSent] = useState(0);
    const done = appNotice?.block === block.id ? appNotice.message : null;

    return (
        <BlockShell settings={block.settings} nested={nested} defaultWidth="narrow">
            {heading && <BlockHeading className={intro ? 'mb-3' : 'mb-8'}>{heading}</BlockHeading>}
            {intro && <p className="text-site-text-muted mb-8 text-lg">{intro}</p>}
            {done && <Notice>{done}</Notice>}
            {/* Somebody who has just sent it does not need to be told they sent it already. */}
            {notice && !done && <Hint {...notice} />}
            {form && <AppForm key={sent} form={form} onDone={() => setSent((count) => count + 1)} />}
        </BlockShell>
    );
}
