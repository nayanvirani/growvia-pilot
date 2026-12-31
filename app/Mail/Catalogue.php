<?php

namespace App\Mail;

/** Known e-mail services. Free limits were read on the providers' own pages on 31 December 2026. */
class Catalogue
{
    public const SERVICES = [
        'mailjet' => ['name' => 'Mailjet', 'cost' => 'Free', 'offer' => '200 a day, 6,000 a month', 'site' => 'https://www.mailjet.com', 'host' => 'in-v3.mailjet.com', 'daily' => 200, 'monthly' => 6000],
        'resend' => ['name' => 'Resend', 'cost' => 'Free', 'offer' => '100 a day, 3,000 a month', 'site' => 'https://resend.com', 'host' => 'smtp.resend.com', 'username' => 'resend', 'daily' => 100, 'monthly' => 3000],
        'mailgun' => ['name' => 'Mailgun', 'cost' => 'Free', 'offer' => '100 a day, 3,000 a month', 'site' => 'https://www.mailgun.com', 'host' => 'smtp.mailgun.org', 'daily' => 100, 'monthly' => 3000],
        'smtp2go' => ['name' => 'SMTP2GO', 'cost' => 'Free', 'offer' => '1,000 a month', 'site' => 'https://www.smtp2go.com', 'host' => 'mail.smtp2go.com', 'monthly' => 1000],
        'mailersend' => ['name' => 'MailerSend', 'cost' => 'Free', 'offer' => '500 a month', 'site' => 'https://www.mailersend.com', 'host' => 'smtp.mailersend.net', 'monthly' => 500],
        'postmark' => ['name' => 'Postmark', 'cost' => 'Free', 'offer' => '100 a month, for testing', 'site' => 'https://postmarkapp.com', 'host' => 'smtp.postmarkapp.com', 'monthly' => 100],
        'brevo' => ['name' => 'Brevo', 'cost' => 'Check', 'offer' => 'Limits could not be confirmed', 'site' => 'https://www.brevo.com', 'host' => 'smtp-relay.brevo.com'],
        'sendgrid' => ['name' => 'SendGrid', 'cost' => 'Free trial', 'offer' => 'Check the length and limits', 'site' => 'https://sendgrid.com', 'host' => 'smtp.sendgrid.net', 'username' => 'apikey'],
        'zeptomail' => ['name' => 'Zoho ZeptoMail', 'cost' => 'First credit free', 'offer' => '10,000 e-mails once, then paid credits', 'site' => 'https://www.zoho.com/zeptomail', 'host' => 'smtp.zeptomail.com', 'username' => 'emailapikey'],
        'ses' => ['name' => 'Amazon SES', 'cost' => 'Paid', 'offer' => '$0.16 per 1,000', 'site' => 'https://aws.amazon.com/ses', 'host' => 'email-smtp.ap-south-1.amazonaws.com'],
        'google' => ['name' => 'Google Workspace', 'cost' => 'Paid', 'offer' => '2,000 a day per user. For small volumes', 'site' => 'https://workspace.google.com', 'host' => 'smtp.gmail.com', 'daily' => 2000],
        'smtp' => ['name' => 'Any SMTP server', 'cost' => 'Your own', 'offer' => 'Host, port, username and password', 'site' => null, 'host' => ''],
    ];
}
