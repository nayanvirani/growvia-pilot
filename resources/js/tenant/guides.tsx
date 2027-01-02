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
    amazon: {
        name: 'Amazon', kind: 'store', about: 'Sign in with Seller Central and approve. 3 minutes.', lead: 'For sellers on Amazon in India and 22 other countries. Products and orders then arrive by themselves, without reports.', need: ['The main account of your Seller Central, not the account of an employee', 'The country where you sell. Connect each country once'],
        approve: 'Amazon shows what the app may do. Tick the box and press **Confirm**. Allow pop-ups for Amazon if nothing opens.', after: 'Your products load first, then the orders of the last 90 days. Amazon gives orders slowly, so the first time can take an hour.',
        may: ['Read your products and orders. We never see your password, your bank details or who your buyers are', 'Change a text or a price, only after approval or inside your own rules', 'Returns and views still come from your reports'],
        fix: ['**Amazon says you are not allowed:** sign in with the main account of the business.', '**A change is not visible:** Amazon checks each change first. This can take a few hours.', '**A product is missing:** it loads only when it has a name at Amazon.', '**Another language:** outside India, a text you send must be in the language of that country. Use **Translate** in the Content Studio first.'],
    },
    amazonads: {
        name: 'Amazon ads', kind: 'channel', about: 'Read what your ads at Amazon cost and sold.', lead: 'For sellers with sponsored ads. Their figures then stand next to your other ads.', need: ['The Amazon account that can open your ads', 'Running or past ads at Amazon'],
        approve: 'Sign in with the account that manages your ads and press **Allow**.', after: '', pick: 'Choose the ad account', may: ['Read campaigns, costs, sales and search words', 'Nothing is changed at Amazon. Switch campaigns off or on there yourself'],
        fix: ['**No ad account listed:** this person has no access to your ads. Ask the account owner for access in the ads console.', '**No figures yet:** Amazon prepares each report. The first one can take an hour.', '**Wrong country:** connect again and choose the country where the ads run.'],
    },
    flipkart: {
        name: 'Flipkart', kind: 'store', about: 'Sign in with the Seller Hub and approve. 3 minutes.', lead: 'Products, prices, stock and orders arrive by themselves, without reports.', need: ['The main account of your Flipkart Seller Hub'],
        approve: 'Sign in with your Seller Hub account and allow access.', after: 'Your products load first, then the orders of the last 90 days.',
        may: ['Read your products and orders. We do not keep names and addresses of buyers', 'Change a price, only after approval or inside your own rules', 'Texts cannot be changed by an app. You download the approved texts and upload them on the Seller Hub'],
        fix: ['**Some orders are missing:** Flipkart does not give orders that it sends from its own warehouses. Upload the order report for those.', '**A price is refused:** it must be in whole rupees and not above the MRP.'],
    },
    ebay: {
        name: 'eBay', kind: 'store', about: 'Sign in and approve. 2 minutes.', lead: 'For sellers who reach buyers in other countries.', need: ['Your eBay seller account'],
        approve: 'Sign in at eBay and press **Agree and Continue**.', after: 'Your listings load first, then the orders of the last year with the fees of eBay.',
        may: ['Read your listings, orders and fees', 'Change a title, a description or a price, only after approval or inside your own rules'], fix: ['**Title refused:** eBay allows at most 80 characters.', '**Variants:** prices of listings with variants can only be changed at eBay.'],
    },
    indiamart: {
        name: 'IndiaMART', kind: 'crm', about: 'Enquiries from buyers arrive here. Uses a key.', lead: 'About 3 minutes. Your enquiries then arrive every 15 minutes, the best ones first.', need: ['A paid package at IndiaMART. Free accounts have no key', 'The phone number of your IndiaMART account'], after: '',
        may: ['Read your enquiries', 'Never answer or change anything at IndiaMART'], fix: ['**The key is not accepted:** IndiaMART ends a key that was not used for 7 days. Make a new one.', '**Asked too often:** use each key in one program only, and wait five minutes between two tries.'],
    },
    mailbox: {
        name: 'Your mailbox', kind: 'crm', about: 'Send approved messages to companies and find their answers.', lead: 'About 5 minutes. Messages to companies then go out from your own address, one by one, and only after you approved each one.', need: ['A mailbox of your business, for example hello@your-shop.com', 'Its password. Gmail, Yahoo and Zoho want an app password'], after: '',
        may: ['Send a message to a company, only after a person approved it', 'Look at sender and subject of new e-mails to find answers to these messages', 'Open only e-mails that answer them or say that a message came back', 'Never delete, move or mark an e-mail, and never give one to an AI'],
        fix: ['**The password is refused:** use an app password, not your usual one.', '**No answer on port 465:** choose 587.', '**Messages land in spam:** send fewer a day, and let your e-mail service check your domain (SPF and DKIM).'],
    },
    csv: {
        name: 'CSV or Excel file', kind: 'store', about: 'For any other platform.', lead: 'For any platform that can export products.', need: ['A CSV or Excel file with one product per row'], after: '', may: ['Store the products from your file'],
        fix: ['**Strange characters:** save the file as CSV UTF-8.', '**Changes do not reach your shop:** export the approved texts and import them there.'],
    },
    meta: {
        name: 'Facebook, Instagram and Meta ads', kind: 'channel', about: 'Publish posts, answer people and read ad results.', lead: 'Publish to your Page and your Instagram account, answer comments and see ad results.', need: ['A Facebook account with access to your Page', 'Access to the ad account, if you want ad results', 'For Instagram: a business or creator account that is linked to your Page'], approve: 'Tick your Page, your Instagram account and, if you use ads, the ad account. Leave the permissions on.', after: '',
        pick: 'Choose the usual place for posts and the ad account', may: ['Publish a post, only after approval or inside your own rules', 'Read comments and messages and send an answer after approval, if your provider offers it', 'Read ad results', 'Start a campaign, switch it off or on or change its daily budget, only if your provider offers it and by your rules'], fix: ['**Your Page is missing:** connect again and tick it.', '**Instagram is missing:** change it to a business account in the Instagram app and link it to your Page. Then connect again.', '**Instagram refuses a picture:** it must be a JPEG photo.', '**Facebook says the app is not available:** your provider is still waiting for Meta’s review.'], make: 'social_caption',
    },
    google: {
        name: 'Google', kind: 'channel', about: 'Read Analytics, search words and Ads results.', lead: 'See visits, search words and Ads results next to your campaigns.', need: ['The Google account that can open your Analytics property', 'Access to Google Ads and to Search Console, if you use them'],
        approve: 'Google asks for each permission separately. Tick every box. A box left empty means that part stays empty here.', after: '', pick: 'Choose what to read', may: ['Read results', 'Start a campaign, switch it off or on or change its daily budget, only if your provider offers it and by your rules', 'Nothing else is changed in your Google account'],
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
