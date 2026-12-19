import type { BlockType } from '@/types/website';
import type { ComponentType } from 'react';
import AnnouncementBlock from './announcement';
import AuthorBlock from './author';
import BreadcrumbsBlock from './breadcrumbs';
import CallToActionBlock from './call-to-action';
import CalloutBlock from './callout';
import CollectionListBlock from './collection-list';
import ContactDetailsBlock from './contact-details';
import EntryFieldsBlock from './entry-fields';
import FaqBlock from './faq';
import FeatureGridBlock from './feature-grid';
import FilesBlock from './files';
import FormBlock from './form';
import GalleryBlock from './gallery';
import HeroBlock from './hero';
import ImageBlock from './image';
import ImageTextBlock from './image-text';
import LogosBlock from './logos';
import OpeningHoursBlock from './opening-hours';
import PortfolioBlock from './portfolio';
import PostListBlock from './post-list';
import PricingTableBlock from './pricing-table';
import RecordChartBlock from './record-chart';
import RecordDetailBlock from './record-detail';
import RecordFormBlock from './record-form';
import RecordListBlock from './record-list';
import RecordNumbersBlock from './record-numbers';
import ReusableSectionBlock from './reusable-section';
import RichTextBlock from './rich-text';
import SectionBlock from './section';
import ServicesBlock from './services';
import SocialLinksBlock from './social-links';
import SpacerBlock from './spacer';
import StatsBlock from './stats';
import TableOfContentsBlock from './table-of-contents';
import TeamBlock from './team';
import TestimonialsBlock from './testimonials';
import type { BlockProps } from './types';
import VideoBlock from './video';

/**
 * Frontend renderer for every block type the server registers
 * (AppServiceProvider::BLOCK_TYPES). BlockRegistryParityTest fails when the
 * two lists differ, so add new types on both sides.
 */
export const blockComponents: { [K in Exclude<BlockType, 'unsupported'>]: ComponentType<BlockProps<K>> } = {
    hero: HeroBlock,
    rich_text: RichTextBlock,
    callout: CalloutBlock,
    image: ImageBlock,
    section: SectionBlock,
    gallery: GalleryBlock,
    image_text: ImageTextBlock,
    feature_grid: FeatureGridBlock,
    call_to_action: CallToActionBlock,
    faq: FaqBlock,
    testimonials: TestimonialsBlock,
    video: VideoBlock,
    spacer: SpacerBlock,
    files: FilesBlock,
    form: FormBlock,
    reusable_section: ReusableSectionBlock,
    services: ServicesBlock,
    team: TeamBlock,
    logos: LogosBlock,
    stats: StatsBlock,
    portfolio: PortfolioBlock,
    contact_details: ContactDetailsBlock,
    opening_hours: OpeningHoursBlock,
    social_links: SocialLinksBlock,
    announcement: AnnouncementBlock,
    post_list: PostListBlock,
    author: AuthorBlock,
    table_of_contents: TableOfContentsBlock,
    pricing_table: PricingTableBlock,
    collection_list: CollectionListBlock,
    entry_fields: EntryFieldsBlock,
    breadcrumbs: BreadcrumbsBlock,
    record_form: RecordFormBlock,
    record_list: RecordListBlock,
    record_numbers: RecordNumbersBlock,
    record_chart: RecordChartBlock,
    record_detail: RecordDetailBlock,
};
