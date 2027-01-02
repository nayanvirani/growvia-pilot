<?php

namespace App\Contacts;

use App\Ai\Writer;
use App\Channels\Channels;
use App\Guard\Rules;
use App\Models\AutoMail;
use App\Models\ContentItem;
use App\Platform\Features;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;

/** Five e-mails that go out by themselves. A person approves each text and switches it on. */
class AutoMails
{
    /** Kind => name, when it goes out, usual days, fewest and most days, and what the writer is told. */
    public const KINDS = [
        'welcome' => ['Welcome', 'Somebody agreed to get your e-mails', 0, 0, 14, 'Welcome a new subscriber. Say in a few sentences who we are and what they can expect from our e-mails.'],
        'basket' => ['Forgotten basket', 'Somebody left the shop with a full basket, 4 hours ago or longer', 0, 0, 0, 'Remind a visitor in a friendly way that there is still something in their basket. Offer help with questions. Do not put them under pressure and do not say that something will sell out.'],
        'thanks' => ['Thank you', 'Days after the first order', 7, 1, 60, 'Thank a customer for their first order. Give one useful tip for using or caring for what we sell, and ask them to write to us if something is wrong.'],
        'refill' => ['Time for more', 'Something they bought may be used up. The time comes from your orders', 0, 0, 0, 'Remind a customer that what they bought some time ago may be used up by now, and that they can find it in our shop.'],
        'winback' => ['We miss you', 'Days after the last order', 180, 30, 720, 'Write to a customer who has not ordered for a long time. Tell them what the shop offers today. No reproach.'],
    ];

    private const RULES = ' Do not promise a discount, a gift or a delivery time. Write to everyone in the group at once: use no name and nothing personal.';

    public function __construct(private TenantContext $context, private Channels $channels, private GroupMails $mails, private Returning $returning, private Rules $rules) {}

    /** What the writer is told for one group of the page "Who comes back?". */
    public static function brief(string $group): string
    {
        return ['best' => 'Write to our most loyal customers. Thank them and show them something new or special from our shop first.', 'new' => self::KINDS['thanks'][5], 'refill' => self::KINDS['refill'][5], 'problem' => 'Write to people who sent something back. Say sorry in one plain sentence, ask what went wrong and invite them to answer this e-mail. Sell nothing and show no product.', 'leaving' => self::KINDS['winback'][5], 'lost' => self::KINDS['winback'][5]][$group].self::RULES;
    }

    public function all(): array
    {
        $own = AutoMail::with('contentItem:id,title,status')->get()->keyBy('kind');
        $seen = $this->channels->sender() !== null;

        return [
            'sender' => $seen, 'kinds' => array_map(function ($kind) use ($own) {
                [$name, $when, $days, $min, $max] = self::KINDS[$kind];
                $mine = $own[$kind] ?? null;

                return ['kind' => $kind, 'name' => $name, 'when' => $when, 'min' => $min, 'max' => $max, 'days' => $mine->days ?? $days, 'active' => $mine->active ?? false, 'problem' => $mine?->problem, 'text' => $mine?->contentItem?->only(['id', 'title', 'status'])];
            }, array_keys(self::KINDS)),
        ];
    }

    public function write(string $kind, Writer $writer): ContentItem
    {
        $item = $writer->content('email', null, self::KINDS[$kind][5].self::RULES);
        $item->update(['meta' => ['auto' => $kind] + ($item->meta ?? []) + array_filter(['link' => $this->context->tenant()->shop_url])]);
        AutoMail::updateOrCreate(['kind' => $kind], ['content_item_id' => $item->id, 'active' => false, 'problem' => null] + (AutoMail::where('kind', $kind)->exists() ? [] : ['days' => self::KINDS[$kind][2]]));

        return $item;
    }

    public function save(string $kind, bool $active, int $days): void
    {
        $mail = AutoMail::with('contentItem')->where('kind', $kind)->first() ?? throw new UserError('Let the agent write the e-mail first.');
        if ($active && $mail->contentItem?->status !== 'approved') {
            throw new UserError('Approve the text first. Then you can switch it on.');
        }
        if ($active && ! $this->channels->sender()) {
            throw new UserError('Connect Mailchimp or Klaviyo first, and choose the audience for your e-mails there.');
        }
        $mail->update(['active' => $active, 'days' => max(self::KINDS[$kind][3], min(self::KINDS[$kind][4], $days)), 'problem' => null]);
        Audit::log($active ? 'auto_mail.on' : 'auto_mail.off', self::KINDS[$kind][0]);
    }

    public function run(): void
    {
        if (! Features::on('automails', $this->context->tenant()) || $this->rules->stopped() || $this->rules->quiet()) {
            return;
        }
        foreach (AutoMail::with('contentItem')->where('active', true)->get() as $mail) {
            $item = $mail->contentItem;
            if ($item?->status !== 'approved') { // Changed after it was approved.
                $this->pause($mail, 'The text was changed. Approve it again and switch this e-mail on.');

                continue;
            }
            $place = $this->channels->sender();
            if (! $place) {
                $this->pause($mail, 'Mailchimp or Klaviyo is no longer connected.');

                continue;
            }
            [$account, $target] = $place;
            $post = ['content_item_id' => $item->id, 'group' => $mail->kind, 'target' => $target['id'], 'target_name' => $target['name'], 'title' => $item->title, 'body' => $item->body, 'link' => $item->meta['link'] ?? null, 'image_url' => $item->meta['image_url'] ?? null];
            $due = $this->returning->due($mail->kind, $mail->days);
            try {
                if ($due) {
                    $this->mails->send($this->channels->mailer($account->provider), $account, $post, $due);
                }
                $mail->update(['problem' => null]);
            } catch (ConnectorException $e) {
                $e->type === 'revoked' || $e->type === 'validation' ? $this->pause($mail, mb_substr($e->getMessage(), 0, 250)) : $mail->update(['problem' => mb_substr($e->getMessage(), 0, 250)]);
            } catch (UserError) {
                // Everyone who is due already got it or got enough e-mails this week.
            }
        }
    }

    private function pause(AutoMail $mail, string $why): void
    {
        $mail->update(['active' => false, 'problem' => $why]);
        Audit::alert('The automatic e-mail “'.self::KINDS[$mail->kind][0]."” was switched off. {$why}", 'error', '/customers/automatic');
    }
}
