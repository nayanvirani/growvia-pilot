import type { ReactNode } from 'react';
import { Bullets, Rich } from '../lib/ui';

/** What each connection page explains. Texts use **bold** for names on the other website. */
export type Guide = { name: string; about: string; lead: string; kind: 'store' | 'channel' | 'crm'; need: string[]; approve?: string; after: string; pick?: string; may: string[]; fix: string[]; make?: string };

export const GUIDES: Record<string, Guide> = {
    shopify: {
        name: 'Shopify', kind: 'store', about: 'Sign in and approve. 2 minutes.', lead: 'About 2 minutes. You need the store owner’s sign-in, or staff access to apps.', need: ['Your store address, for example my-shop.myshopify.com'],
        approve: 'Shopify opens and lists the permissions. Check the store name, then press **Install**.', after: 'Products load first, then orders. A large catalogue can take several minutes.', may: ['Read products and orders', 'Change a listing or a price, only after approval or inside your own rules'],
        fix: ['**Wrong store opened:** sign out of Shopify and start again.', '**Permission missing:** ask the store owner to approve the app.'],
    },
    woocommerce: {
        name: 'WooCommerce', kind: 'store', about: 'Uses a key from WordPress. 5 minutes.', lead: 'About 5 minutes. You need administrator access to WordPress.', need: ['Your shop address, starting with https://', 'A WordPress administrator account'], after: 'We test the key first. If it works, your products start loading.',
        may: ['Read products and orders', 'Change a listing or a price, only after approval or inside your own rules'], fix: ['**Not found:** permalinks are set to Plain, or the address is wrong.', '**Not allowed:** the key has no Read/Write permission.', '**No answer:** a security plugin or firewall may block the connection.'],
    },
    etsy: {
        name: 'Etsy', kind: 'store', about: 'Sign in and approve. 2 minutes.', lead: 'About 2 minutes. Sign in as the shop owner.', need: ['Your Etsy e-mail and password. You enter them at Etsy, never here'], approve: 'Check that the right shop is shown, then allow access.', after: 'Active listings and orders load. They update once an hour.',
        may: ['Read your shop, listings and orders', 'Update a listing, only after approval or inside your own rules'], fix: ['**No shop found:** this Etsy account has no open shop.', '**Title refused:** Etsy allows at most 140 characters.'],
    },
    alibaba: {
        name: 'Alibaba.com', kind: 'store', about: 'Products only. Sign in as a seller.', lead: 'For suppliers. It brings in products, not orders.', need: ['Your Alibaba.com seller account'], approve: 'Sign in as the seller and allow access.', after: 'Your products load and update once an hour.', may: ['Read your products', 'Update a product text, only after approval or inside your own rules'],
        fix: ['**Access refused:** your account type may not allow it. Use a CSV file instead.'],
    },
    csv: {
        name: 'CSV file', kind: 'store', about: 'For any other platform.', lead: 'For any platform that can export products.', need: ['A CSV file with one product per row'], after: '', may: ['Store the products from your file'],
        fix: ['**Strange characters:** save the file as CSV UTF-8.', '**Changes do not reach your shop:** export the approved texts and import them there.'],
    },
    meta: {
        name: 'Facebook and Meta ads', kind: 'channel', about: 'Publish posts and read ad results.', lead: 'Publish to your Page and see ad results.', need: ['A Facebook account with access to your Page', 'Access to the ad account, if you want ad results'], approve: 'Tick your Page and, if you use ads, the ad account. Leave the permissions on.', after: '',
        pick: 'Choose the Page and the ad account', may: ['Publish a post, only after approval or inside your own rules', 'Read ad results', 'Switch a campaign off or on or change its daily budget, only if your provider offers it and by your rules'], fix: ['**Your Page is missing:** connect again and tick it.', '**Facebook says the app is not available:** your provider is still waiting for Meta’s review.'], make: 'social_caption',
    },
    google: {
        name: 'Google', kind: 'channel', about: 'Read Analytics, search words and Ads results.', lead: 'See visits, search words and Ads results next to your campaigns.', need: ['The Google account that can open your Analytics property', 'Access to Google Ads and to Search Console, if you use them'],
        approve: 'Google asks for each permission separately. Tick every box. A box left empty means that part stays empty here.', after: '', pick: 'Choose what to read', may: ['Read results', 'Switch a campaign off or on or change its daily budget, only if your provider offers it and by your rules', 'Nothing else is changed in your Google account'],
        fix: ['**No properties listed:** this Google account has no access. Ask for Viewer access.', '**No website in the list:** add your shop at search.google.com/search-console first and prove that it is yours. Then connect Google again.', '**A campaign has no results:** use the tracking link from the campaign page.'],
    },
    pinterest: {
        name: 'Pinterest', kind: 'channel', about: 'Publish Pins to your boards.', lead: 'Publish Pins to your own boards.', need: ['A Pinterest business account', 'At least one board'], approve: 'Allow access to boards and Pins.', after: '', pick: 'Choose your usual board', may: ['See your boards', 'Create a Pin, only after approval or inside your own rules'],
        fix: ['**No boards listed:** create one at Pinterest, then press Refresh.', '**Others cannot see the Pin:** your provider still has trial access.'], make: 'pin',
    },
    linkedin: {
        name: 'LinkedIn', kind: 'channel', about: 'Publish posts on your company Page.', lead: 'Reach shops and buyers with posts on your company Page.', need: ['A LinkedIn Page for your company', 'The role “Super admin” on that Page'], approve: 'Check the name of the app, then press **Allow**.', after: '', pick: 'Choose the Page for your posts',
        may: ['See the Pages you manage', 'Publish a post, only after approval or inside your own rules'], fix: ['**No Page found:** ask for the role Super admin on your Page, then connect again.', '**Needs reconnect after about 60 days:** LinkedIn ends connections after that time. You get a notice. Connect again with one click.', '**Photo refused:** use a JPG, PNG or GIF.'], make: 'social_caption',
    },
    youtube: {
        name: 'YouTube', kind: 'channel', about: 'Upload finished videos to your channel.', lead: 'Film your video script, add the file and publish it after approval.', need: ['The Google account that owns your YouTube channel', 'A finished video as MP4, MOV or WebM'], approve: 'Choose your channel and tick both boxes.', after: '', pick: 'Choose your channel',
        may: ['See the name of your channel', 'Upload a video, only after approval', 'Nothing else in your channel is changed or deleted'], fix: ['**No channel found:** create a channel at YouTube with this account first.', '**The video stays private:** YouTube does this until it has checked the app of your provider.', '**Upload refused:** new channels may upload only a few videos a day. Try again tomorrow.'], make: 'video_script',
    },
    hubspot: {
        name: 'HubSpot', kind: 'crm', about: 'Send good companies to your customer list.', lead: 'Companies from the Lead Finder appear in HubSpot, where your sales team works.', need: ['A HubSpot account. The free one is enough', 'The right to install apps in it. Ask a super admin if you do not have it'], approve: 'Choose your account, then press **Connect app**.', after: 'Open a company in the Lead Finder and press Send to HubSpot.',
        may: ['Look for a company', 'Add a company, or fill its empty fields, only after approval or inside your own rules', 'Never replace or delete what your team wrote'], fix: ['**You cannot install it:** ask a super admin of your HubSpot account.', '**Two companies with the same name:** add the website in the Lead Finder, so the right one is found.'],
    },
    klaviyo: {
        name: 'Klaviyo', kind: 'channel', about: 'Send e-mail campaigns.', lead: 'Send approved e-mails to people who signed up.', need: ['A Klaviyo account. Sign in as its owner or an admin', 'A list of people who agreed to get e-mail', 'A default sender, in Klaviyo under Settings > Organization'], approve: 'Check the account name and press **Allow**.', after: '', pick: 'Choose your list',
        may: ['See your lists', 'Add customers who agreed', 'Send a campaign, only after approval or inside your own rules', 'Read opens and clicks'], fix: ['**No default sender:** set it in Klaviyo, then press Refresh the list.', '**Extra lists in Klaviyo:** their names end with “(CommercePilot group)”. Each belongs to one e-mail. You may delete them after it was sent.'], make: 'email',
    },
    mailchimp: {
        name: 'Mailchimp', kind: 'channel', about: 'Send e-mail campaigns.', lead: 'Send approved e-mails to people who signed up.', need: ['A Mailchimp account', 'An audience of people who agreed to get e-mail'], approve: 'Sign in and allow access.', after: '', pick: 'Choose your audience',
        may: ['See your audiences', 'Send a campaign, only after approval or inside your own rules', 'Read opens and clicks'], fix: ['**Sending refused:** verify your sender address in Mailchimp first.'], make: 'email',
    },
};

export const rich = (items: string[]): ReactNode => <Bullets items={items.map((x) => <Rich>{x}</Rich>)} />;
