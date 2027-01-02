import type { Tone } from '../lib/ui';

export type Brand = { name: string; logo_url?: string; support_email?: string };
export type Workspace = { id: number; name: string; timezone: string; plan: string; suspended: boolean; client: boolean; brand: Brand | null; role: string; onboarded: boolean; abilities: string[]; features: string[] };
export type Me = { user: { id: number; name: string; email: string; pending_email: string | null; verified: boolean; two_factor: boolean }; agree: Record<string, number>; tenants: Workspace[] };
export type PlanState = { status: string; period_end: string; read_only_at: string; trial: boolean; ending: boolean; claimed: boolean };
export type Notices = { plan: PlanState & { managed: boolean }; broken: { name: string; provider: string }[]; stopped: { at: string; by: string | null } | null; provider_stopped: boolean; problems: number; pending: number; unread: number; items: { id: number; level: string; message: string; link: string | null; read_at: string | null; created_at: string }[]; working: boolean; to_connect: number; news: NewsItem[] };
export type NewsItem = { id: number; title: string; body: string; link: string | null; tone: string; created_at: string };
export type Usage = { key: string; label: string; used: number; limit: number; extra?: number }[];
export type AgentStep = { key: string; title: string; about: string; status: 'todo' | 'now' | 'done' | 'skipped' | 'failed'; note: string | null; link: string | null; started?: string; agent?: string };
export type Run = { id: number; kind: string; title: string; goal?: string; status: string; steps: AgentStep[]; question?: string | null; result?: { text: string; result: string; measured: string[]; possible: string[]; not_known: string[] } | null; resume_at?: string | null; spent?: number; pending?: number; products?: number; created_at?: string; finished_at?: string | null; doubts?: { approval_id: number; id: number; title: string; questions: Question[] }[] };
export const KINDS: [string, string][] = [['', 'Not chosen'], ['shop', 'I have my own online shop'], ['export', 'I export or sell to companies'], ['marketplace', 'I sell on a marketplace, such as Etsy or Alibaba.com'], ['agency', 'I work for several clients']];
/** Asked at the start. Key, name, what it takes. */
export const SELLS: [string, string, string][] = [['shopify', 'My own Shopify shop', 'You sign in'], ['woocommerce', 'WooCommerce', 'You copy two keys'], ['amazon', 'Amazon', 'You sign in or upload a report'], ['flipkart', 'Flipkart', 'You sign in or upload a report'], ['meesho', 'Meesho', 'You upload a report'], ['indiamart', 'IndiaMART', 'You copy one key'], ['etsy', 'Etsy', 'You sign in'], ['ebay', 'eBay', 'You sign in or upload a report'], ['alibaba', 'Alibaba.com', 'You sign in'], ['other', 'Another marketplace', 'You upload a report']];
export const LIST_EXAMPLE = 'Blue table runner, 899, hand printed cotton, 40 x 180 cm\nSet of 4 napkins, 450';
export const LIST_HINT = 'The name is enough. If you know them, add the price and a few words after commas.';
export type Question = { text: string; answer: string | null; kind?: string };
export type Picture = { id: number; source: 'ai' | 'photo'; prompt: string | null; created_at: string; sizes: Record<string, string> };
export type Version = { id: number; reason: string; title: string; body: string | null; meta: Record<string, any> | null; by: string | null; created_at: string };
export type Item = {
    translations: { id: number; title: string; status: string; language: string }[]; parent_id: number | null;
    id: number; type: string; channel: string | null; title: string; body: string | null; status: string; scheduled_at: string | null; published_at: string | null; external_url: string | null; results: { likes: number; comments: number; shares: number; reach: number | null } | null; campaign_id: number | null; product_id: number | null;
    meta: Record<string, any> | null; warnings: string[] | null; questions: Question[] | null; destination: { manual?: boolean; account_id?: number; target?: string; target_name?: string } | null;
    product?: { id: number; title: string; url: string | null; images: string[] | null } | null; campaign?: { id: number; name: string } | null;
    prompt_version: string | null; rating: { good: boolean; reasons: string[] | null; note: string | null } | null;
    pictures: Picture[]; can_make_pictures: boolean; picture_credits: number; ai_picture: boolean;
    comments: { id: number; text: string; user_id: number | null; by: string | null; created_at: string }[]; versions: Version[];
    market: { name: string; score: number; checks: { label: string; text: string | null; passed: boolean }[]; rules: { title: number; bullets: number; bullet: number; words: number }; words: { word: string; used: boolean }[] } | null;
    auto: string | null; group: { name: string; people: number | null } | null;
    video: { ready: boolean; max_mb: number; part: number } | null;
    film: { credits: number; idea: string; photo: boolean; state: { status: 'making' | 'failed'; at: string; idea: string; shape: string; seconds: number; photo: boolean; error?: string } | null } | null;
    provider: string | null; places: { account_id: number; provider: string; target: string; name: string; default: boolean }[]; open_approval: { id: number; status: string; needs: string | null; error: string | null } | null;
};

/** Kept the same as Prompts::LANGUAGES on the server. */
export const LANGUAGES = ['English', 'Hindi', 'Gujarati', 'Marathi', 'Bengali', 'Tamil', 'Telugu', 'German', 'French', 'Spanish', 'Italian', 'Dutch', 'Portuguese', 'Polish', 'Swedish', 'Danish', 'Turkish', 'Arabic', 'Japanese', 'Korean', 'Chinese'];
/** Kept the same as Ratings::REASONS on the server. */
export const REASONS: Record<string, string> = { fact: 'It said something that is not true', long: 'It was too long', short: 'It was too short', tone: 'It did not sound like us', general: 'It was too general' };
export const TYPES: Record<string, string> = { listing: 'Product text', translated_listing: 'Translated product text', market_listing: 'Marketplace text', social_caption: 'Social post', pin: 'Pin', email: 'E-mail', blog_outline: 'Blog outline', ad_copy: 'Ad copy', creative_brief: 'Photo brief', outreach: 'Message to a buyer', blog_post: 'Blog post', landing_page: 'Landing page', video_script: 'Video script' };
/** Kept the same as Prompts::CREDITS on the server. Every other text uses 1. */
export const CREDITS: Record<string, number> = { blog_post: 3, landing_page: 3, video_script: 2 };
export type Scene = { seconds: number; picture: string; words: string };
export const PROVIDERS: Record<string, string> = { shopify: 'Shopify', woocommerce: 'WooCommerce', etsy: 'Etsy', alibaba: 'Alibaba.com', indiamart: 'IndiaMART', mailbox: 'Your mailbox', csv: 'CSV file', web: 'Read from your website', amazon: 'Amazon', amazonads: 'Amazon ads', flipkart: 'Flipkart', meesho: 'Meesho', shopsy: 'Shopsy', snapdeal: 'Snapdeal', myntra: 'Myntra', ajio: 'AJIO', tatacliq: 'Tata CLiQ', nykaa: 'Nykaa', jiomart: 'JioMart', ondc: 'ONDC', blinkit: 'Blinkit', zepto: 'Zepto', instamart: 'Instamart', ebay: 'eBay', walmart: 'Walmart', other: 'Marketplace', meta: 'Facebook', google: 'Google', pinterest: 'Pinterest', mailchimp: 'Mailchimp', klaviyo: 'Klaviyo', linkedin: 'LinkedIn', youtube: 'YouTube', hubspot: 'HubSpot' };
export const STATUS: Record<string, [string, Tone]> = {
    draft: ['Draft', 'off'], review: ['Needs approval', 'wait'], approved: ['Approved', 'info'], scheduled: ['Scheduled', 'ok'], published: ['Published', 'ok'], rejected: ['Rejected', 'off'], failed: ['Did not work', 'bad'],
    pending: ['Needs approval', 'wait'], waiting: ['Waiting for a connection', 'wait'], executing: ['In progress', 'info'], executed: ['Done', 'ok'], cancelled: ['Replaced', 'off'], overdue: ['Waited too long', 'off'],
    connected: ['Working', 'ok'], needs_reconnect: ['Needs reconnect', 'bad'], disconnected: ['Disconnected', 'off'],
    queued: ['In line', 'off'], running: ['Working', 'info'], retrying: ['Trying again', 'wait'], succeeded: ['Done', 'ok'], paused: ['Paused', 'wait'], stopped: ['Stopped', 'off'], done: ['Done', 'ok'],
    new: ['Found', 'off'], qualified: ['Approved', 'info'], contacted: ['Contacted', 'info'], replied: ['Replied', 'ok'], opportunity: ['Opportunity', 'wait'], won: ['Won', 'ok'], lost: ['Lost', 'off'], suppressed: ['Do not contact', 'bad'],
    planning: ['Planning', 'off'], active: ['Active', 'ok'], finished: ['Finished', 'off'], complete: ['Finished', 'ok'],
    trialing: ['Trial', 'info'], past_due: ['Payment overdue', 'wait'], expired: ['Read-only', 'bad'], suspended: ['Suspended', 'bad'],
};
export const ROLES: Record<string, string> = { owner: 'Owner', admin: 'Admin', approver: 'Approver', marketer: 'Marketer', analyst: 'Analyst', readonly: 'Read-only' };
export const scoreTone = (n: number): Tone => (n >= 80 ? 'ok' : n >= 50 ? 'wait' : 'bad');
export const FIGURES: Record<string, string> = { meta_ads: 'Meta ads', google_ads: 'Google Ads', amazon_ads: 'Amazon ads', flipkart_ads: 'Flipkart ads', google_analytics: 'Google Analytics', mailchimp: 'Mailchimp', klaviyo: 'Klaviyo', pinterest: 'Pinterest' };
