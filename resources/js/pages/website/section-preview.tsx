import type { PublicBlock } from '@/types/website';
import { PageRenderer } from '@/website/page-renderer';
import PublicLayout from '@/website/public-layout';

/** A reusable section's draft, shown on its own between the site header and footer. */
export default function SectionPreview({
    name,
    entry,
    blocks,
    document_title,
}: {
    name: string;
    /** For a collection's entry page layout: the entry it is shown with. */
    entry: string | null;
    blocks: PublicBlock[];
    document_title: string;
}) {
    return (
        <PublicLayout title={document_title}>
            <div className="bg-site-primary text-site-primary-contrast px-6 py-2 text-center text-sm font-medium" role="status">
                Previewing the draft of “{name}”{entry && ` with “${entry}”`}. Pages using it still show the published version.
            </div>
            {blocks.length > 0 ? (
                <PageRenderer blocks={blocks} preview />
            ) : (
                <p className="text-site-text-muted py-site-section text-center">This section has no blocks yet.</p>
            )}
        </PublicLayout>
    );
}
