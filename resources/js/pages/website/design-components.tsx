import type { PublicBlock } from '@/types/website';
import { Buttons } from '@/website/links';
import { BlockList } from '@/website/page-renderer';
import PublicLayout from '@/website/public-layout';

/**
 * Every component in the previewed design, rendered with the real public
 * blocks and sample content (Design page > preview > Components).
 */
const SAMPLE_BLOCKS: PublicBlock[] = [
    {
        id: 'sample-hero',
        type: 'hero',
        data: {
            variant: 'centered',
            heading: 'A headline that sets the tone',
            subheading: 'Supporting text in the body font, sized and spaced by your typography settings.',
            image: null,
            buttons: [
                { label: 'Primary action', url: '#', style: 'primary' },
                { label: 'Secondary', url: '#', style: 'outline' },
            ],
        },
        settings: { alignment: 'center' },
    },
    {
        id: 'sample-features',
        type: 'feature_grid',
        data: {
            heading: 'Cards and icons',
            intro: 'Feature cards follow your card style, corner radius, border and shadow.',
            columns: 3,
            items: [
                {
                    icon: 'zap',
                    title: 'Fast to set up',
                    description: 'Short descriptions use the muted text colour.',
                    link: { label: 'Learn more', url: '#' },
                },
                { icon: 'shield-check', title: 'Secure by default', description: 'Links use the primary colour.', link: null },
                { icon: 'heart', title: 'Made with care', description: 'Spacing follows your density setting.', link: null },
            ],
        },
        settings: { background: 'surface' },
    },
    {
        id: 'sample-testimonials',
        type: 'testimonials',
        data: {
            variant: 'grid',
            heading: 'Testimonials',
            items: [
                {
                    quote: 'A quote shown in a card, to check readability on surfaces.',
                    name: 'Example name',
                    position: 'Founder',
                    company: 'Northwind',
                    image: null,
                },
                {
                    quote: 'Another quote with a longer line of text so you can judge the line height.',
                    name: 'Example name',
                    position: null,
                    company: null,
                    image: null,
                },
            ],
        },
        settings: {},
    },
    {
        id: 'sample-faq',
        type: 'faq',
        data: {
            heading: 'Questions',
            items: [
                { question: 'How does the FAQ look?', answer: 'Answers open below their question.' },
                { question: 'Does it follow the theme?', answer: 'Yes: borders, text colours and fonts all come from the theme.' },
            ],
        },
        settings: { width: 'narrow' },
    },
    {
        id: 'sample-cta',
        type: 'call_to_action',
        data: {
            variant: 'split',
            heading: 'A call to action on the primary colour',
            text: 'Button text switches between light and dark to stay readable.',
            buttons: [{ label: 'Get started', url: '#', style: 'secondary' }],
        },
        settings: { background: 'primary' },
    },
];

const SWATCHES = [
    ['Primary', 'bg-site-primary'],
    ['Secondary', 'bg-site-secondary'],
    ['Accent', 'bg-site-accent'],
    ['Background', 'bg-site-background'],
    ['Surface', 'bg-site-surface'],
    ['Border', 'bg-site-border'],
    ['Success', 'bg-site-success'],
    ['Warning', 'bg-site-warning'],
    ['Error', 'bg-site-error'],
] as const;

export default function DesignComponents() {
    return (
        <PublicLayout title="Design components">
            <section className="max-w-site py-site-section mx-auto px-6">
                <p className="text-site-primary text-sm font-semibold tracking-wide uppercase">Typography</p>
                <h1 className="font-site-heading mt-3 text-5xl tracking-tight">Heading one</h1>
                <h2 className="font-site-heading mt-6 text-4xl tracking-tight">Heading two</h2>
                <h3 className="font-site-heading mt-6 text-3xl">Heading three</h3>
                <h4 className="font-site-heading mt-6 text-xl">Heading four</h4>
                <p className="max-w-site-content mt-6 text-lg">
                    Body text in a paragraph. It uses your body font, weight and line height, with{' '}
                    <a href="#" className="text-site-primary underline underline-offset-2">
                        a link
                    </a>{' '}
                    in the primary colour.
                </p>
                <p className="text-site-text-muted max-w-site-content mt-3">Muted text, used for descriptions and dates.</p>

                <p className="text-site-primary mt-12 text-sm font-semibold tracking-wide uppercase">Buttons</p>
                <Buttons
                    className="mt-4"
                    buttons={[
                        { label: 'Primary', url: '#', style: 'primary' },
                        { label: 'Secondary', url: '#', style: 'secondary' },
                        { label: 'Outline', url: '#', style: 'outline' },
                    ]}
                />

                <p className="text-site-primary mt-12 text-sm font-semibold tracking-wide uppercase">Colours</p>
                <ul className="mt-4 grid grid-cols-3 gap-3 sm:grid-cols-5 lg:grid-cols-9">
                    {SWATCHES.map(([label, swatch]) => (
                        <li key={label} className="text-sm">
                            <span className={`${swatch} border-site-border rounded-site block h-12 border`} aria-hidden="true" />
                            <span className="text-site-text-muted mt-1.5 block">{label}</span>
                        </li>
                    ))}
                </ul>
            </section>

            <BlockList blocks={SAMPLE_BLOCKS} />
        </PublicLayout>
    );
}
