import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { day, money, number, when } from '../lib/format';
import { method, METHODS } from '../lib/payments';
import { Area, Button, Card, Field, Grid, Load, More, Mut, Note, Page, Pill, Rich, Row, Rows, Select, Split, Tabs } from '../lib/ui';
import { GUIDES } from './guides';
import { useMe } from './me';
import { OldNews } from './News';

type Kind = 'payment' | 'plan' | 'credits' | 'question';
type Asked = { id: number; kind: Kind; status: string; message: string | null; answer: string | null; created_at: string; answered_at: string | null; amount: string | null; currency: string | null; method: string | null; reference: string | null; paid_on: string | null; months: number | null; credits: number | null; plan: { name: string } | null; user: { name: string } | null };
type Data = { requests: Asked[]; plans: { id: number; name: string; price_inr: number | null }[]; support_email: string | null; today: string };

const KINDS: Record<Kind, string> = { payment: 'I have paid', plan: 'Another plan', credits: 'More AI credits', question: 'Question' };

/** Question, answer in steps, and the page where it is done. */
const TOPICS: [string, string[], [string, string]][] = [
    ['Why did my sales fall?', ['Open **Problems** and press **Why did sales change?**. You see which shop and which products are behind it.', 'Each reason says how sure it is. “High trust” is measured, for example a stock of 0. The others only fit in time.', 'Below it says what nobody can know yet, and how to change that.'], ['See the reasons', '/problems/why']],
    ['What may I sell next month?', ['Open **Forecast**. You see the likely amount and a range. About 8 of 10 months land inside it.', '**Each product** says how long your stock lasts and until when to order.', '**How exact it was** shows how wrong the forecast was for the last months. Without 8 weeks of orders there is none.'], ['Open the forecast', '/forecast']],
    ['Where can I earn more, and what may go wrong?', ['Open **Problems and chances** and choose **Chances** or **Risks**.', 'Each chance shows how it was counted. Press **I will do it** for a task, or **Not for us**.', 'After 30 days the app looks what came of it.'], ['See the chances', '/chances']],
    ['How do I decide about an order or a price?', ['Open **Decisions** and press **Help me decide**. Choose a product.', 'You see each option: what it brings, what happens if it goes badly, and the money it needs.', 'Save what you chose and why. After 30 days you see the result. The app never orders anything.'], ['Help me decide', '/decisions/new']],
    ['Is there enough money in the bank?', ['Open **Money in the bank** and enter what is there today.', 'Add rent, wages and tax once. Unpaid invoices and expected sales are counted by themselves.', 'Look at the lowest point. Only owners and admins see this page.'], ['Open the money plan', '/money']],
    ['How do I find a new product?', ['Open **New products**. Press **Find ideas**, or check an idea of your own.', 'Enter what one piece would cost. Then you see what may stay.', '**Gaps** shows what people search near your shop and you do not have.'], ['See new products', '/new-products']],
    ['How do I add an invoice of a supplier?', ['Open **Invoices** and upload the PDF, Word or text file. It is read without AI, and the file is not kept.', 'Check what was read. Choose your product for each line, and correct what is marked.', 'Press **Use it**. The new costs count for your profit and your lowest prices. An offer changes nothing.', 'Write down when you paid. The app never pays anything itself.'], ['Open the invoices', '/documents']],
    ['How do I tell the AI my goals and decisions?', ['Open **AI Agent > What it knows** and press **Add something**.', 'Choose **A goal** or **A decision**. Plans and answers then follow it. It never goes into a text for buyers.', 'Add a day if it is only true for some time. After that day you are asked.'], ['Open what it knows', '/agent/knowledge']],
    ['What do I do with a problem?', ['Open **Problems** and look at it. Then give it to somebody, or solve it yourself and press **Solved**.', 'After 7 days the app checks whether it is really gone. If not, it is back in the list.', 'If it is none, press **Not a problem**. You hear nothing about it for 60 days.'], ['Open the problems', '/problems']],
    ['What is the weekly plan?', ['Open **Weekly plan**. It lists up to 7 tasks, the most useful first, each with its reason.', 'Press **Let the agent do it** for one task, or **Approve the plan** to start all of them. Tasks only you can do go to your task list.', 'A week later the page shows what happened after each task.'], ['Open the plan', '/week']],
    ['How do I add Amazon, Flipkart or Meesho?', ['Open **Integrations** and choose your marketplace. Download a report there, as CSV or Excel, and upload it here.', 'Check what each column means. Next month this happens by itself.', 'You see the result before anything is saved. Names and addresses of buyers are never kept.'], ['Choose a marketplace', '/connect']],
    ['Can Amazon, Flipkart or eBay connect directly?', ['Open **Integrations** and look for the marketplace under **Stores**. If it says **Connect**, sign in there once.', 'Products and orders then arrive by themselves. Returns and views still come from your reports.', 'Until your provider has switched it on, upload the reports. Nothing is lost when you connect later.'], ['Open Integrations', '/connect']],
    ['Where are all my pictures?', ['Open **Marketing Studio > Files**. Upload your own pictures there and write down who made them and where you may use them.', 'In a post press **Choose from your files**. A picture whose permission has ended cannot be used.'], ['Open the files', '/studio/files']],
    ['I am not sure about a request. Can I see more first?', ['Open the request under **Approvals** and press **Ask for more proof**.', 'You see what your own figures say. If you write a question, your team also gets a task to answer it.'], ['Open Approvals', '/approvals']],
    ['How do I limit what one person can use?', ['Open **Settings > Team** and press **Limits** next to the person. Write down how many AI credits they may use each month.', 'Work the agent does by itself does not count. Owners get a message when the credits of the whole workspace run low.'], ['Open the team', '/settings/team']],
    ['Who may approve costs for ads?', ['Open **Settings > Team** and press **Limits** next to a person. Enter the most money one approval may cost.', 'It counts when an ad is started or its budget is raised. Above the limit, or in another currency, an owner must decide. Owners have no limit.'], ['Open your team', '/settings/team']],
    ['Is there a report for the whole month?', ['Yes. In the first days of a month you get one for the month that is over, next to the month before.', 'You find it under **Analytics** with the weekly reports. Switch it off under **Settings**.'], ['Open Analytics', '/analytics']],
    ['How do my pictures get the colours of my brand?', ['Open **Marketing Studio > Brand** and press **Add a colour**. You can add up to five.', 'AI pictures use them around your product. The product keeps its real colours.'], ['Open your brand', '/studio/brand']],
    ['Can I see the sales of certain days, one shop or one brand?', ['Open **Analytics** and press **Choose dates**. Above the chart you can also choose a shop or a brand.', 'Below the chart you see how much money was given back.'], ['Open Analytics', '/analytics']],
    ['Where do visitors leave my shop?', ['Connect Google Analytics under **Integrations** and choose your shop there.', 'Open **Analytics > Where visitors leave**. It shows how many people look, use the basket and buy, and what got worse.'], ['Open Analytics', '/analytics']],
    ['How do I make a banner?', ['Open **Marketing Studio > Files** and press **Make a banner**. Say what it should show and choose a shape.', 'One part stays calm for your words. Check that your product looks right before you use it.'], ['Open the files', '/studio/files']],
    ['What is planned for this month?', ['Open **Weekly plan > Next 30 days**. It spreads the most useful tasks over four weeks and shows whether you reach your goals.'], ['Open the plan', '/week/month']],
    ['Why did something disappear from Approvals?', ['Requests that wait too long are taken off the list, because their prices and texts are old. You find them under **History**, and the draft is still there.'], ['Open the history', '/approvals?show=history']],
    ['How do I post on Instagram?', ['You need a business or creator account on Instagram that is linked to your Facebook Page.', 'Connect Facebook under **Integrations** and tick both.', 'Write a post and choose your Instagram account under **Publish to**. It needs a JPEG photo. A link in the text cannot be pressed on Instagram.'], ['Write a post', '/studio/new?type=social_caption']],
    ['Somebody commented on my post. How do I answer?', ['Open **Campaigns > Comments and messages**. The agent can write an answer for you.', 'It goes out only after approval. Private messages must be answered within 24 hours. Later you answer in the inbox of Facebook or Instagram.'], ['Open the messages', '/campaigns/inbox']],
    ['How do I see my ads on Amazon or Flipkart?', ['Amazon: open **Integrations > Amazon ads**, choose your country and sign in. The figures come by themselves.', 'Flipkart, Meesho and others: download the ads report there and upload it under **Integrations**. Choose **Ads and what they brought**.', 'A report may cover at most 31 days. The newest one counts.'], ['Open your ads', '/campaigns/ads']],
    ['Can I sell on Amazon in another country?', ['Open **Integrations > Amazon** and choose the country before you sign in. Connect each country once.', 'Its orders keep their own currency. Nothing is converted.', 'Send texts in the language of that country.'], ['Connect Amazon', '/connect/amazon']],
    ['Are my products seen on Amazon?', ['Upload the traffic report of the marketplace under **Integrations > What each one allows**.', 'Open **Research Lab > On marketplaces**. It shows which products are seen but not opened, or opened but not bought.'], ['Open the figures', '/research/visible']],
    ['What do buyers complain about?', ['Open **Campaigns > Reviews**. Reviews are sorted by topic, with what to do about each one.', 'Press **Write an answer**. Check the text, copy it and post it in your shop yourself.'], ['Open the reviews', '/campaigns/reviews']],
    ['Do I send my orders in time?', ['Open **Analytics > Sending and cancellations**. It counts orders that were sent late, arrived late or were cancelled, for each week and each shop.', 'If your shop has no date of its own, enter how many days you promise. Later days then count as late.', 'eBay and Flipkart do not tell us the day of sending. There only cancellations count, or you upload a report with these dates.'], ['Open sending', '/analytics/sending']],
    ['Do my e-mails arrive?', ['Open **Customers > Do e-mails arrive?**. It counts e-mails that came back and people who pressed “spam”, from Mailchimp and Klaviyo.', 'If too many come back, mailboxes start to block you. The page then says what to do, and you get a notice.'], ['Open the page', '/customers/arrive']],
    ['How do tags work?', ['Open a company in the **Lead Finder** or a product and write a word of your own under **Tags**, for example “Trade fair”.', 'In the list you can then choose a tag. Only your team sees tags.', 'An automation can add a tag by itself, or ask whether one is there.'], ['Open the Lead Finder', '/leads']],
    ['How do I stop ads for products that are nearly gone?', ['Open **AI Agent > What it may do** and enter how many pieces must be in stock.', 'With fewer pieces no ad can be started or raised. For a running ad that was started here, you are asked to switch it off.'], ['Open the limits', '/agent/rules']],
    ['How do I see what discounts cost me?', ['Open **Analytics**. Under the chart you see the discounts of this time and their part of the full price.', 'To plan a new one, open **What if?** and enter a discount. You see how many more pieces you must sell.'], ['Open What if?', '/analytics/what-if']],
    ['Why does it say that my text is almost the same as another?', ['The app compares each new text with your earlier ones. Buyers and Google like new words better.', 'Change the text and save it. The warning goes away when it is different enough.'], ['Open the studio', '/studio']],
    ['How did my posts do?', ['Open **Campaigns > How posts did**. It shows likes, comments and views of posts from the last 30 days.', 'Facebook, Instagram, YouTube, Pinterest and LinkedIn are counted. Each network counts in its own way.'], ['Open your posts', '/campaigns/posts']],
    ['Why do products come back?', ['Upload the returns report of your marketplace.', 'Open **Analytics > Stock and returns**. It shows the reasons and the products that come back most.'], ['Open stock and returns', '/analytics/stock']],
    ['How do I plan an offer?', ['Open **Campaigns > Offers** and press **Plan an offer**. You see what stays for you with each product.', 'On the first day ask for the offer prices. After the last day ask for the old prices. Both wait for your yes under **Approvals**.'], ['Open the offers', '/campaigns/offers']],
    ['Where do I see enquiries from IndiaMART?', ['Open **Lead Finder > Enquiries** and press **Connect a source**. You need a key from IndiaMART.', 'The best enquiries come first. Open one and let the agent write an answer. Check it and send it yourself.', 'The form on your own website can send its messages here too.'], ['Open the enquiries', '/leads/enquiries']],
    ['The same product is on Amazon and in my shop. What do I do?', ['Open **Products > Match products**. The app suggests listings that are the same product. Press **Yes, the same**.', 'Then its stock is counted once, its cost counts everywhere, and **Analytics > By channel** shows where you earn the most.', 'For a set of several products, open the product and press **Build a set**.'], ['Match products', '/products/match']],
    ['How do I write a text for Amazon or Flipkart?', ['Open the product and choose the marketplace under **Texts for marketplaces**. The agent follows its rules and writes the title, short points and hidden search words.', 'Check the list on the right, change what you like and send it for approval.', 'After approval, download the file and upload it on your seller page.'], ['Open your catalogue', '/products/catalogue']],
    ['How do I ask about my sales?', ['Open **Ask about your shop** and write your question.', 'The answer uses only your own figures and names its source. Numbers it could not find in them are marked.', 'If a figure is missing, the page shows which account to connect.'], ['Ask a question', '/ask']],
    ['How do I teach the AI about my shop?', ['Open **AI Agent** and then **What it knows**.', 'Answer the questions, and confirm what was read on your shop page.', 'You can also let it read a Word or text file. You check each fact before it is used.'], ['Open what it knows', '/agent/knowledge']],
    ['How do I get several texts from one idea?', ['Open **Marketing Studio** and press **Make something**.', 'Describe your idea, choose a product and tick the texts you need. The button shows how many AI credits they use.', 'Your agent writes them in the background. Check each one before you use it. Blog posts show the pages they are based on.'], ['Make something', '/studio/new']],
    ['How do I keep my own words in translations?', ['Open **Marketing Studio > Word list** and add words such as “Block print”.', 'Write how each one is called in Hindi, German or another language.', 'Translations use exactly these words. A text without them shows a warning.'], ['Open the word list', '/studio/words']],
    ['How do I build an automation with a question?', ['Open **Automations**, press **Build your own** and then **Add a step > Question**.', 'Choose what to look at, for example “Sold in 30 days is more than 5”. Then add the steps for yes and for no.', 'Press **Test it**. The coloured boxes show which way it would go. Older versions can be restored at any time.'], ['Build an automation', '/automations/new']],
    ['How much do I really earn?', ['Open **Analytics > Profit**. It takes products, delivery, fees and ads off your sales of the last 30 days.', 'If a cost is missing, no profit is shown. The page says what to add and where.', 'Under **What if** you can try another price before you change it. It also shows what the next 30 days may bring.'], ['Open the profit', '/analytics/profit']],
    ['Are my ads worth the money?', ['Connect Meta or Google and choose your ad account.', 'Open **Campaigns > Ads**. It shows what each campaign cost and brought, and warns you when money is lost.', 'Each warning says what to do. If your provider allows it, you can switch a campaign off right there, after approval.'], ['Open the ads', '/campaigns/ads']],
    ['Why do visitors not buy?', ['Open **Products** and press **Why do visitors not buy?**', 'The app reads the product pages like a customer and lists what is missing, for example the size or the delivery time.', 'Let the agent write a better text, or make a task for the rest.'], ['Check product pages', '/products/pages']],
    ['How do I see which companies may buy?', ['Open **Lead Finder > Stages**. Each card is one stage, from found to won.', 'Change the stage when a company answers. On its page you can enter what the order could be worth and who takes care of it.', 'Under **Score** you decide what counts most when companies are sorted.'], ['Open the stages', '/leads/stages']],
    ['How do I change the price of one size or colour?', ['Open the product under **Products**. Under **Price check** choose the variant, enter the new price and press **Ask for approval**.', 'It works for Shopify and WooCommerce. On other marketplaces change variants there.', 'If the variant cannot be chosen, save the product once in your shop, so that it is read again.'], ['Open your products', '/products']],
    ['How do I watch other shops?', ['Open **Research Lab > Competitors** and add a shop address.', 'The first look remembers how things are. After that you see every Monday what changed: prices, new products, delivery and articles.', 'Shops that do not want to be read by programs are left alone.'], ['Open Competitors', '/research/shops']],
    ['Why does Google not show my products?', ['Open **Research Lab > Google check** and press **Check my shop**.', 'Repair the red problems first. Each one says what to do.', 'Let the agent write missing titles and descriptions, approve them, and check again.'], ['Open the Google check', '/research/google']],
    ['How do I start?', ['Open the **AI Agent** and give the address of your shop.', 'Press **Build everything for me**. It writes listings, keywords, posts, campaigns and finds buyers.', 'Check the results under **Approvals**. Nothing goes out before that.'], ['Open the AI Agent', '/agent']],
    ['I have no website. How do I add my products?', ['Open **Products** and press **Add products**.', 'Type one product per line. The name is enough. You can add the price and a few words after commas.', 'Press **Save products**. The agent can then write their texts and posts.'], ['Add products', '/products/new']],
    ['How do approvals work?', ['Everything that changes your shop, publishes or contacts somebody waits under **Approvals**.', 'Open one, read it, then press **Approve** or **Reject**. You can write why, and the agent makes a better one.', 'Only owners and admins can approve.'], ['Open Approvals', '/approvals']],
    ['How do I improve a product text?', ['Open a product. The score shows what is missing.', 'Press **Write a better listing** and check the draft.', 'After approval it is saved in your shop. For products from a file, export them and import the file yourself.'], ['Open Products', '/products']],
    ['How do I improve many products at once?', ['Open **Products** and tick up to 25 products.', 'Press **Write better listings**. The agent works in the background, so you can close the page.', 'Check the new texts under **Approvals**.'], ['Open Products', '/products']],
    ['What happens when a connection stops working?', ['You get an e-mail and see a red note on every page.', 'Open **Connect** and sign in again. It takes about 2 minutes.', 'Approved posts and shop texts wait. They go out after you connect the same account again.'], ['Open your connections', '/connect']],
    ['What if I change a product in my shop myself?', ['Your own text is safe. Before an approved text goes live, the app looks at your shop again.', 'If the text there is not the one the new text was written for, nothing is replaced. You get a notice.', 'Open **Approvals > History**, compare both texts, and press **Replace it anyway** or keep yours.'], ['Open Approvals', '/approvals?show=history']],
    ['Can I undo a change in my shop?', ['Open the product and press **Put back the old text**, or press **Undo** under **Approvals > History**.', 'Your shop gets its old text back, with its formatting. If somebody changed the listing in the shop since then, nothing is touched.', 'This works for Shopify, WooCommerce and Etsy, for changes approved from now on.'], ['Open the history', '/approvals?show=history']],
    ['How do I publish a post?', ['Connect Facebook or Pinterest under **Integrations**.', 'Make a text in the **Marketing Studio**, choose the place and a date.', 'Approve it. It goes out at that time by itself.'], ['Open the Marketing Studio', '/studio']],
    ['How do I move a planned post?', ['Open **Marketing Studio > Calendar** and drag the text to another day.', 'For another time, or on a phone, open the text, change the date and press **Move to this time**.', 'It stays approved, because only the time changes. Texts that are already approved can be moved by owners and admins.'], ['Open the calendar', '/studio/calendar']],
    ['What sells best, and did a new text help?', ['Open **Analytics**. It shows your sales, the products sold most often, and how many pieces sold before and after each new listing.', 'The comparison appears 7 days after a listing changed.'], ['Open Analytics', '/analytics']],
    ['How do I find buyers?', ['Describe your ideal customer under **Lead Finder**.', 'Press **Find companies**, choose the good ones and add them.', 'Let the agent write a message. Nobody is contacted before you approve it. With a connected mailbox it then goes out from your address, without one you send it yourself.'], ['Open the Lead Finder', '/leads']],
    ['Who is buying right now?', ['Open **Lead Finder > Ideal customers** and write words under **Buying signs**, such as “new store opening” or “suppliers wanted”. The agent suggests some when it gets to know your business.', 'A company that uses such words gets 10 points more, and its page says why. The page also says how well its details were checked.'], ['Open ideal customers', '/leads/ideal']],
    ['How do I send e-mails to my customers?', ['Import your customers and confirm who agreed to e-mails.', 'Connect Mailchimp or Klaviyo and add the people who agreed.', 'Write an e-mail in the **Marketing Studio** and approve it.'], ['Open Customers', '/customers']],
    ['Why does the AI ask “Is this true?”', ['It asks when a text says something your product data does not clearly state.', 'Answer yes or no. The app remembers it for this product and does not ask again.', 'You can add facts yourself, and things it must never say, under **Facts for the AI** on the page of the product.'], ['Open Products', '/products']],
    ['How do I know what to order again?', ['Open **Products**. When something may run out within two weeks, a note at the top leads to the list.', 'The list shows how long the stock lasts and how many pieces are enough for 30 days. Press **Make a task** to remember it.', 'It needs a connected shop that reports stock and at least two weeks of orders.'], ['Open the list', '/products/restock']],
    ['Which words should my products use?', ['Open **Research Lab > Keywords**. The words come from your research, and you can add your own.', 'The list shows how many products use each word. Press **Write about it** to fill a gap.', 'Press **Do not use** for a word that does not fit. The AI then leaves it out.'], ['Open the keywords', '/research/keywords']],
    ['Do I earn enough with my prices?', ['Open **Products** and press **Check your prices**. Enter your fees and the share that should stay for you.', 'Enter what each product costs you. Products that lose money come first.', 'The page of a product shows its lowest price and what a discount costs you. You change the price in your shop yourself.'], ['Open the price check', '/products/prices']],
    ['Can I teach the AI what I like?', ['Open a text and press **Good** or **Not good**. Say what should be better.', 'The reason you give when you reject a text counts too.', 'Under **Marketing Studio > Brand voice** you see what the AI learned. Press **Do not use** to take a remark out.'], ['Open the brand voice', '/studio/brand']],
    ['Why does the app say “Different than usual”?', ['Every morning the app compares the orders of the last 7 days with your eight weeks before.', 'It tells you when orders stop, drop or jump, when many are cancelled, or when a steady product stops selling.', 'It needs a connected shop with nine weeks of orders and at least 10 orders in a usual week. It cannot know the reason, so look at your shop first.'], ['Open the Command Center', '/']],
    ['Which products do not sell?', ['Open **Products** and press **See products that are not selling**. The list shows what is in stock but had no sale for 60 days.', 'Improve the text, write a post about it, or make a task to check the price.', 'It needs a connected shop that reports stock and more than 60 days of orders.'], ['Open the list', '/products/still']],
    ['How do I see if things got better since I started?', ['Open **Analytics > Before and now** and choose the last month before you started.', 'Add the figures you know, such as visits and inquiries. Orders and sales come from your shop when it covers the whole month.', 'Each new month the app reminds you to add the figures. Then you see both months next to each other.'], ['Open Before and now', '/analytics/progress']],
    ['How do I get a text in another language?', ['Choose the language when you make a new text, or set the usual one under **Settings**.', 'For a text you already have: approve it, open it and use **Other languages**.', 'A translated product text is for you to copy into your shop. The app does not change your shop with it.'], ['Marketing Studio', '/studio']],
    ['How do I sign out a lost phone, or delete my account?', ['Open **Settings > Your account**. **Where you are signed in** shows every device.', 'Press **Sign out all other devices** and change your password.', 'At the bottom of the same page you can leave the workspace or delete your account.'], ['Your account', '/settings/sign-in']],
    ['How do I talk about a text, or get an old one back?', ['Open the text and write under **Comments**. Only your team sees it, and the writer gets an e-mail.', 'Every change keeps the old wording. Open **Earlier versions** and press **Use this version**.', 'A text that was already approved needs approval again.'], ['Open the Marketing Studio', '/studio']],
    ['Can the app watch my market?', ['Open a finished question in the **Research Lab** and tick **Ask this again every month**.', 'You get a notice, and the page shows what changed. Up to 5 questions can repeat, and each run uses 1 AI credit.'], ['Open the Research Lab', '/research']],
    ['How do I share work in my team?', ['Open **Tasks**, press **Change** on a task and choose who does it. They get an e-mail.', 'Tick **Only my tasks** to see your own work.'], ['Open Tasks', '/tasks']],
    ['How do I write to one group of customers?', ['Open **Customers** and choose a country, or people who bought more than once.', 'Choose a separate audience and add the people shown there who agreed.', 'Write an e-mail for that audience in the **Marketing Studio** and approve it.'], ['Open Customers', '/customers']],
    ['Can I stop a bad ad from here?', ['Open **Campaigns > Ads**. Press **Change** next to a campaign, or the button below a warning.', 'The change waits under **Approvals**. After you approve it, the app changes your ad account.', 'The agent never spends more without you. Under **AI Agent > Rules and limits** you decide whether it may switch off bad ads alone.'], ['Open Ads', '/campaigns/ads']],
    ['How do I start a new ad?', ['Open **Campaigns > Ads** and enter at the bottom what you want to spend in 30 days. Then press **Start an ad**.', 'Choose Google or Facebook and Instagram, a product and a country. The agent writes the words, and you change them.', 'Enter a daily budget and the last day, and send it for approval. Nothing starts without a person, and it must fit into your plan. You can switch it off on the same page.'], ['Start an ad', '/campaigns/ads/new']],
    ['How do I make my ads better?', ['Open **Campaigns > Ads**. **Searches that bring sales** shows words to add as keywords, and **Searches that cost money and brought nothing** shows words to shut out.', '**Where your ads were shown** marks places that bring little. **Bids to look at** says where to bid more or less.', 'You make these changes in your ad account. Change one thing at a time.'], ['Open Ads', '/campaigns/ads']],
    ['What do people type into Google to find me?', ['Connect Google and choose your website from Search Console.', 'Open **Research Lab > Google search**. **Good chances** shows words where you are almost at the top.', 'Press **Write about it**, or improve a product that fits the word.'], ['Open Google search', '/research/search']],
    ['How do I test a new product title?', ['Open **Campaigns > Page tests** and add the small script to your shop once.', 'Choose a product and write the new title, or a short line below it. Look at the preview, then press **Start the test**.', 'Half of your visitors see the new page. Wait until enough people took part, then keep the page that sells more.'], ['Open Page tests', '/campaigns/page-tests']],
    ['Who buys from me again?', ['Open **Customers > Who comes back**. It shows how many buy again and sorts your customers into four groups.', 'Press **Prepare** next to a group. The agent writes an e-mail, and you approve it.', 'In larger groups one in ten gets no e-mail. So you can see whether it really helped.'], ['Open Who comes back', '/customers/returning']],
    ['Can AI make a film for me?', ['Write a **Video script** in the Marketing Studio. On its page press **Make a film with AI**.', 'Say what should be seen and choose the length. The price in credits is shown before you start. It takes some minutes.', 'Watch the film before you use it, because AI can get details wrong. You confirm that it is honest, and YouTube shows that it was made by AI.', 'If no film can be made, your credits come back. No button? Then AI films are not switched on for you yet.'], ['Marketing Studio', '/studio']],
    ['How do I get a video on YouTube?', ['Connect YouTube. Then write a **Video script** in the Marketing Studio.', 'Film the scenes and add the finished file on the page of the script. Say who may see it and whether it is made for children.', 'Send it for approval. After that the app uploads it to your channel.'], ['Connect YouTube', '/connect/youtube']],
    ['How do I post on LinkedIn?', ['Connect LinkedIn and choose your company Page.', 'Open a post and choose the Page under **Publish to**. Then send it for approval.', 'LinkedIn ends the connection after about 60 days. You get a notice and connect again.'], ['Connect LinkedIn', '/connect/linkedin']],
    ['How do I get companies into HubSpot?', ['Connect HubSpot. Then open a company in the **Lead Finder** and press **Send to HubSpot**.', 'After approval it is added there. If it exists already, only empty fields are filled and the stage moves forward.', 'An automation can do this for every company you approve. Use the action **Send to HubSpot**.'], ['Open the Lead Finder', '/leads']],
    ['Can e-mails go out by themselves?', ['Open **Customers > Automatic e-mails**. There are five: welcome, forgotten basket, thank you, time for more and win-back.', 'Let the agent write the text, approve it, then switch it on.', 'Only people who agreed get them, each only once, and never more e-mails a week than you allow under **AI Agent > What it may do**.'], ['Open Automatic e-mails', '/customers/automatic']],
    ['When and where do people buy from me?', ['Open **Analytics > Your buyers**. It shows the days and times with the most orders, the countries, the usual order value and what is bought together.', 'Plan your posts shortly before the busy time, and offer products together that people already buy together.', 'It needs at least 30 orders from a connected shop. It never shows single buyers.'], ['Open Your buyers', '/analytics/buyers']],
    ['How do I find out what works for my shop?', ['Open **Campaigns > Try and learn** and press **Suggest ideas**, or add your own.', 'Press **Try it** and choose how long. Change only this one thing, and compare the same figure before and after.', 'Add the result when the task reminds you. The AI then builds on what went better.'], ['Open Try and learn', '/campaigns/tests']],
    ['How do I set a target for a campaign?', ['Open the campaign, choose what you want to reach, for example 500 visits, and add the first and last day.', 'It starts and ends by itself on those days. The app never changes ad spend.', 'The progress comes from your connected accounts. **Copy** makes a new campaign with the same settings.'], ['Open Campaigns', '/campaigns']],
    ['How do I try an automation safely?', ['Open the automation and press **Test it**.', 'The boxes show what every step would do with your newest product, order or company. Nothing is written or sent.', 'Then press **Save and turn on**. While it is on, you can save changes as a draft first.'], ['Open Automations', '/automations']],
    ['What are AI credits?', ['Each text, picture or search uses credits of your plan. They start again every month.', 'When they are gone, the agent waits and continues with the new ones.', 'You can see what is left under **Plan and usage** and ask for more.'], ['Open Plan and usage', '/settings/plan']],
    ['How do I renew or change my plan?', ['Pay as described under **Plan and usage**.', 'Press **I have paid** and give the reference. We check it and update your plan.', 'You get a notice when it is done.'], ['Open Plan and usage', '/settings/plan']],
    ['How do I follow up with a buyer?', ['Send the approved message, then tick its task. The company is marked as contacted and a reminder is set for one week later.', 'When it is due, open the company and press **Write a short reminder**. Approve it like the first one.', 'You can change or remove the reminder on the page of the company. When you mark it as replied, won or lost, the reminder goes away.'], ['See who is due', '/leads?follow_up=due']],
    ['Can the app send my messages to companies?', ['Open **Integrations > Your mailbox** and connect the mailbox of your business. Write your name and postal address into the signature.', 'Open a company, enter its e-mail address under **How to reach them** and let the agent write. The approval shows who gets which text.', 'After approval it goes out from your address, two minutes apart, not in your quiet hours and never more a day than you allow. Until then you can press **Do not send it**.'], ['Connect your mailbox', '/connect/mailbox']],
    ['How does the app know that a company answered?', ['Every 15 minutes it looks at sender and subject of new e-mails in your inbox. It opens only answers to messages you sent from here.', 'The company moves to **Replied**, you get a notice and the text stands in its history. If the answer is “no” or “stop”, the company goes on your do-not-contact list.', 'Nothing in your mailbox is changed, and no e-mail is given to an AI.'], ['Open the Lead Finder', '/leads']],
    ['How fast do I answer buyers?', ['Open **Lead Finder > Enquiries**. Above the list you see how long buyers usually wait, and who has waited longer than a day.', 'The time ends when you press **Copy and mark as answered**.'], ['Open the enquiries', '/leads/enquiries']],
    ['Does writing to companies work?', ['Open **Lead Finder > Results**. It shows how many companies answered, how long it took and which kind answers most.', 'Change the status of a company when it answers or buys. When your mailbox is connected, answers are found by themselves.'], ['Open Results', '/leads/results']],
    ['Where is my receipt?', ['Open **Settings > Plan** and press **Receipt** next to the payment.', 'Press **Print or save as PDF**.', 'Add your company name, address and tax number on the same page.'], ['Open Plan', '/settings/plan']],
    ['What is the note for the day?', ['Every morning your home page shows how yesterday went and what needs you first. It counts and uses no AI credits.', 'Under **Settings** you can let the AI agent write it, which uses 1 credit on days with something to say, get it by e-mail too, or switch it off.'], ['Open Settings', '/settings']],
    ['I sell in several currencies. Can I see one sum?', ['Open **Analytics**. When you have sales in more than one currency, **All currencies together** comes first. Choose the currency there.', 'It uses the daily rates of the European Central Bank, so the sum is about right. The exact sums for each currency stand below.'], ['Open Analytics', '/analytics']],
    ['How do I tell buyers my smallest order?', ['Open **Lead Finder > Ideal customers** and enter it under **Your smallest order, in pieces**.', 'The agent names it in first messages. When somebody asks for fewer pieces, you see it at the enquiry and the draft asks politely for more.'], ['Open ideal customers', '/leads/ideal']],
    ['Can one person do more or less than the role?', ['Open **Settings > Team** and press **Choose** next to the person. Tick what this person may do.', 'You can only give what you may do yourself. A new role resets the choice.'], ['Open Team', '/settings/team']],
    ['How do I add people?', ['Open **Settings > Team** and press **Invite someone**.', 'Choose the role: a marketer writes, an approver only approves, an admin also approves and connects accounts, an analyst only looks.', 'They get a link by e-mail that works for a few days.'], ['Open Team', '/settings/team']],
    ['How do I get or delete my data?', ['Lists have **Export CSV**. **Settings > Workspace** downloads everything in one file.', 'The owner can delete the workspace there. This cannot be undone.'], ['Open Settings', '/settings']],
];

export function Help() {
    const { can, workspace } = useMe();
    const [words, setWords] = useState('');
    const q = useGet<Data>('/requests');
    const w = words.trim().toLowerCase();
    const topics = TOPICS.filter(([t, s]) => !w || `${t} ${s.join(' ')}`.toLowerCase().includes(w));
    const guides = Object.entries(GUIDES).filter(([, g]) => !w || `connect ${g.name}`.toLowerCase().includes(w));
    return (
        <Page title="Help" lead="Short answers, step by step. Ask us when yours is not here." actions={!workspace.client && <><Button to="/help/feedback">Give feedback</Button><Button kind="main" to="/help/ask">Ask support</Button></>}>
            <Split side={
                <Load q={q}>
                    {(d) => (
                        <>
                            <Card title="Your requests">
                                {d.requests.length ? <Rows>{d.requests.map((r) => <Request key={r.id} r={r} />)}</Rows> : <Mut>{workspace.client ? 'Your agency manages this workspace. Ask them when you need help.' : 'You have not asked anything yet.'}</Mut>}
                            </Card>
                            <OldNews />
                            {d.support_email && <Card title="By e-mail"><p>Write to <a className="link break-all" href={`mailto:${d.support_email}`}>{d.support_email}</a>.</p></Card>}
                        </>
                    )}
                </Load>
            }>
                <Field label="Search the answers" value={words} onValue={setWords} placeholder="approve, credits, Shopify" />
                {topics.map(([title, steps, [label, to]]) => (
                    <More key={title} title={title}>
                        <ol className="flex list-decimal flex-col gap-1.5 pl-5">{steps.map((s) => <li key={s}><Rich>{s}</Rich></li>)}</ol>
                        {(to !== '/customers' || can('content.write')) && <Button to={to}>{label}</Button>}
                    </More>
                ))}
                {guides.length > 0 && (
                    <Card title="Connect an account">
                        <Mut>Each guide shows every step on the other website and what to press there.</Mut>
                        <Row>{guides.map(([key, g]) => <Button key={key} to={`/connect/${key}`}>{g.name}</Button>)}</Row>
                    </Card>
                )}
                {!topics.length && !guides.length && <Note>No answer has these words. {!workspace.client && <Link className="font-bold underline" to="/help/ask">Ask support</Link>}</Note>}
            </Split>
        </Page>
    );
}

function Request({ r }: { r: Asked }) {
    const about = [r.plan?.name, r.months && `${r.months} ${r.months === 1 ? 'month' : 'months'}`, r.credits && `${number(r.credits)} credits`, r.amount && money(r.amount, r.currency), r.method && method(r.method), r.reference, r.paid_on && `paid on ${day(r.paid_on.slice(0, 10))}`].filter(Boolean).join(', ');
    return (
        <li className="flex flex-col gap-1.5 py-3">
            <Row between><b>{KINDS[r.kind]}</b><Pill tone={r.status === 'open' ? 'wait' : 'ok'}>{r.status === 'open' ? 'Waiting for an answer' : 'Answered'}</Pill></Row>
            {about && <p className="break-words">{about}</p>}
            {r.message && <p className="break-words whitespace-pre-wrap">{r.message}</p>}
            <Mut small>{[r.user?.name, when(r.created_at)].filter(Boolean).join(', ')}</Mut>
            {r.answer && <Note tone="ok"><p className="break-words whitespace-pre-wrap">{r.answer}</p></Note>}
        </li>
    );
}

export function Ask() {
    const { can, workspace } = useMe();
    const [params] = useSearchParams();
    const q = useGet<Data>('/requests');
    const manages = can('workspace.manage');
    const wanted = params.get('kind') as Kind;
    const kind: Kind = manages && wanted in KINDS ? wanted : 'question';
    if (workspace.client) return <Page title="Ask support" back={['Help', '/help']}><Note>Your agency manages this workspace. Ask them directly.</Note></Page>;
    return (
        <Page title="Ask support" lead="We answer here and by e-mail." back={['Help', '/help']}>
            {manages && <Tabs items={(Object.keys(KINDS) as Kind[]).map((k) => [KINDS[k], `/help/ask?kind=${k}`, k === kind])} />}
            <Load q={q}>{(d) => <AskForm key={kind} kind={kind} d={d} planId={params.get('plan')} />}</Load>
        </Page>
    );
}

function AskForm({ kind, d, planId }: { kind: Kind; d: Data; planId: string | null }) {
    const go = useNavigate();
    const { workspace } = useMe();
    const { send, busy, errors } = useSend();
    const mine = d.plans.find((p) => (planId ? String(p.id) === planId : p.name === workspace.plan)) ?? d.plans[0];
    const price = (id: string, months: string) => { const p = d.plans.find((x) => String(x.id) === id)?.price_inr; return p ? String(p * Number(months)) : ''; };
    const f = useForm({ plan_id: String(mine?.id ?? ''), months: '1', amount: mine ? price(String(mine.id), '1') : '', currency: 'INR', method: 'upi', reference: '', paid_on: d.today, credits: '', message: '' }, errors);
    const change = (patch: { plan_id?: string; months?: string }) => f.setValues((v) => { const n = { ...v, ...patch }; return { ...n, amount: price(n.plan_id, n.months) || (patch.plan_id ? '' : n.amount) }; });
    const v = f.values;
    const message = { message: v.message || null };
    const body = { payment: { plan_id: Number(v.plan_id), months: Number(v.months), amount: Number(v.amount), currency: v.currency.toUpperCase(), method: v.method, reference: v.reference, paid_on: v.paid_on, ...message }, plan: { plan_id: Number(v.plan_id), ...message }, credits: { credits: Number(v.credits), ...message }, question: message }[kind];
    const plans: [number, string][] = d.plans.map((p) => [p.id, `${p.name}${p.price_inr === null ? '' : `, ${money(p.price_inr)} a month`}`]);
    return (
        <Card title={{ payment: 'Tell us what you paid', plan: 'Which plan do you want?', credits: 'How many credits do you need?', question: 'What do you want to know?' }[kind]}>
            <form className="flex flex-col gap-4" onSubmit={f.submit(() => send({ path: '/requests', body: { kind, ...body }, say: 'Sent. We will answer soon.', then: () => go('/help') }))}>
                {kind === 'payment' && (
                    <>
                        <Grid min={220}>
                            <Select label="Plan" value={v.plan_id} onValue={(x) => change({ plan_id: x })} error={errors.plan_id} options={plans} />
                            <Select label="For how long" value={v.months} onValue={(x) => change({ months: x })} error={errors.months} options={[['1', '1 month'], ['3', '3 months'], ['6', '6 months'], ['12', '1 year']]} />
                            <Field label="Amount" type="number" min={0} step="0.01" {...f.at('amount')} required />
                            <Field label="Currency" {...f.at('currency')} required />
                            <Select label="Paid by" {...f.at('method')} options={METHODS.filter(([k]) => k !== 'complimentary')} />
                            <Field label="Paid on" type="date" {...f.at('paid_on')} required />
                        </Grid>
                        <Field label="Reference" {...f.at('reference')} hint="The transaction number in your UPI or bank app, so that we can find it" required />
                    </>
                )}
                {kind === 'plan' && <Select label="Plan" {...f.at('plan_id')} options={plans} />}
                {kind === 'credits' && <Field label="Credits" type="number" min={1} {...f.at('credits')} hint="We answer with the price. They do not run out of date." required />}
                <Area label={kind === 'question' ? 'Your question' : 'Anything else? (optional)'} rows={kind === 'question' ? 6 : 3} {...f.at('message')} required={kind === 'question'} hint={kind === 'question' ? 'Do not send passwords or keys.' : undefined} />
                <Row><Button to="/help">Cancel</Button><Button submit kind="main" busy={busy}>Send</Button></Row>
            </form>
        </Card>
    );
}
