import { Dribbble, Facebook, Globe, Instagram, Linkedin, Twitter, Youtube } from 'lucide-react';
import type { ComponentType, SVGProps } from 'react';
import { GithubMark } from './github-mark';

/**
 * Social networks editors can link to. Keys must match
 * App\Services\Design\DesignDocument::SOCIAL_NETWORKS.
 */
export const socialNetworks: Record<string, { label: string; icon: ComponentType<SVGProps<SVGSVGElement>> }> = {
    x: { label: 'X', icon: Twitter },
    facebook: { label: 'Facebook', icon: Facebook },
    instagram: { label: 'Instagram', icon: Instagram },
    linkedin: { label: 'LinkedIn', icon: Linkedin },
    youtube: { label: 'YouTube', icon: Youtube },
    github: { label: 'GitHub', icon: GithubMark },
    dribbble: { label: 'Dribbble', icon: Dribbble },
    tiktok: { label: 'TikTok', icon: Globe },
    mastodon: { label: 'Mastodon', icon: Globe },
    bluesky: { label: 'Bluesky', icon: Globe },
    threads: { label: 'Threads', icon: Globe },
    website: { label: 'Website', icon: Globe },
};

export function socialNetwork(network: string) {
    return socialNetworks[network] ?? socialNetworks.website;
}

/** Hosts of the networks whose links the header shows as icons. */
const NETWORK_HOSTS: Record<string, string> = {
    'github.com': 'github',
    'x.com': 'x',
    'twitter.com': 'x',
    'linkedin.com': 'linkedin',
    'youtube.com': 'youtube',
    'instagram.com': 'instagram',
    'facebook.com': 'facebook',
    'dribbble.com': 'dribbble',
};

/** The social network a link points to, or null for any other link. */
export function socialNetworkForUrl(url: string): string | null {
    try {
        const host = new URL(url).hostname.replace(/^www\./, '');

        return NETWORK_HOSTS[host] ?? null;
    } catch {
        return null;
    }
}
