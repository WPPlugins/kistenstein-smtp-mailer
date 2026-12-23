=== Kistenstein SMTP Mailer ===
Contributors: kistenstein
Tags: smtp, email log, email, microsoft 365, gmail
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email through SMTP, Microsoft 365 or Google, with Swiss and European host templates, routing and a detailed email log.

== Description ==

Kistenstein SMTP Mailer sends all emails of your WordPress site through an authenticated connection and shows you exactly what happened. Everything is included; nothing is locked or sold separately.

**What is different here**

* More than 70 templates, with the hosts used in Switzerland, Germany, Austria and the rest of Europe
* Optional server detection from the email address, only with your consent
* Backup connection and routing rules with and/or groups
* Detailed log with the origin of every message down to plugin, function, file and line
* Connection check without sending, domain check with SPF, DKIM, DMARC, reverse DNS and blocklists

**Connections**

* Any SMTP server
* Microsoft 365 through the Microsoft Graph API (client credentials, no mailbox password)
* Google / Gmail through the Gmail API (sign in with Google)
* Outlook.com and single Microsoft accounts (sign in with Microsoft)
* Zoho Mail (sign in with Zoho)
* Direct APIs: Amazon SES, Brevo, Elastic Email, Mailgun, Mailjet, MailerSend, Mandrill, Postmark, Resend, SendGrid, SendLayer, SMTP.com, SMTP2GO and SparkPost

**Control and insight**

* Resend and forward messages, export as CSV, Excel or EML, store attachments, print
* Reports by subject and source, open and click tracking (off by default), weekly summary, dashboard widget
* Background sending with limits per minute, hour, day, week and month, pause switch
* Switch off individual WordPress emails
* Error log, warning in the admin bar, Site Health tests
* Read-only abilities for AI tools through the WordPress Abilities API (off by default)
* Settings export and import, WP-CLI commands, multisite support, log access for chosen roles

**Failure notifications**

* Email, Slack, Microsoft Teams, Discord, webhook and SMS (Twilio), with a minimum interval to avoid floods

**Email log**

* Status, recipients, subject, content, attachments, size and server response
* Origin of every message: plugin, theme or WordPress, with function, file, line and call chain
* Visitor details: IP address, proxy IP, user agent, referrer, user (off by default; IP addresses can be shortened)
* Choose which columns you see, filter by status, source and date, search
* Attachments can be stored with the message (off by default); they are kept in the database, the plugin writes no files

**Easy start**

* Import settings from WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP, SMTP Mailer, Solid Mail, WP SMTP, GoSMTP, SureMail, Mailgun, SMTP2GO, Postmark and Brevo
* Guided setup and test email with the dialogue of the mail server
* While another mail plugin is active, this plugin only logs, so you can switch over safely

Secrets are stored encrypted. One-time links and passwords are removed before messages are saved to the log.

== External services ==

This plugin sends email, so it connects to the mail server or email service that you set up. Nothing is contacted before you configure a connection, start a search or a check yourself, or switch on a feature described below. The plugin has no server of its own and collects no usage data.

= Sending email =

Used when you choose the connection. Data sent for every message: sender, recipients (including copies), subject, content, headers and attachments, together with your login, key or access token. Data sent when you save the connection: your login, key or token in a request that only reads, to check that it works.

* **Your own SMTP server** (any host you enter). Terms and privacy: those of your provider.
* **Microsoft** (Microsoft 365 and Outlook.com; login.microsoftonline.com for the sign-in, graph.microsoft.com for sending). Terms: https://www.microsoft.com/servicesagreement Privacy: https://www.microsoft.com/privacy/privacystatement
* **Google** (accounts.google.com for the sign-in, oauth2.googleapis.com for tokens, gmail.googleapis.com for sending). Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy
* **Zoho Mail** (accounts.zoho.* for the sign-in, mail.zoho.* for sending, in the data center you choose). Terms: https://www.zoho.com/terms.html Privacy: https://www.zoho.com/privacy.html
* **Amazon SES** (email.<region>.amazonaws.com). Terms: https://aws.amazon.com/service-terms/ Privacy: https://aws.amazon.com/privacy/
* **Brevo** (api.brevo.com). Terms: https://www.brevo.com/legal/termsofuse/ Privacy: https://www.brevo.com/legal/privacypolicy/
* **Elastic Email** (api.elasticemail.com). Terms: https://elasticemail.com/resources/usage-policies/terms-of-use Privacy: https://elasticemail.com/resources/usage-policies/privacy-policy
* **Mailgun** (api.mailgun.net or api.eu.mailgun.net). Terms: https://www.mailgun.com/legal/terms/ Privacy: https://www.mailgun.com/legal/privacy-policy/
* **Mailjet** (api.mailjet.com). Terms: https://www.mailjet.com/legal/terms/ Privacy: https://www.mailjet.com/legal/privacy-policy/
* **MailerSend** (api.mailersend.com). Terms: https://www.mailersend.com/legal/terms-of-use Privacy: https://www.mailersend.com/legal/privacy-policy
* **Mandrill / Mailchimp Transactional** (mandrillapp.com). Terms: https://mailchimp.com/legal/terms/ Privacy: https://www.intuit.com/privacy/statement/
* **Postmark** (api.postmarkapp.com). Terms: https://postmarkapp.com/terms-of-service Privacy: https://postmarkapp.com/privacy-policy and https://postmarkapp.com/eu-privacy
* **Resend** (api.resend.com). Terms: https://resend.com/legal/terms-of-service Privacy: https://resend.com/legal/privacy-policy
* **SendGrid** (api.sendgrid.com or api.eu.sendgrid.com). Terms: https://www.twilio.com/en-us/legal/tos Privacy: https://www.twilio.com/en-us/legal/privacy
* **SendLayer** (console.sendlayer.com). Terms: https://sendlayer.com/terms-of-service/ Privacy: https://sendlayer.com/privacy-policy/
* **SMTP.com** (api.smtp.com). Terms: https://www.smtp.com/policies/terms-and-conditions/ Privacy: https://www.smtp.com/policies/privacy-policy/
* **SMTP2GO** (api.smtp2go.com). Terms: https://www.smtp2go.com/terms/ Privacy: https://www.smtp2go.com/privacy/
* **SparkPost** (api.sparkpost.com or api.eu.sparkpost.com, a service of Bird). Terms: https://bird.com/legal/terms Privacy: https://bird.com/legal/privacy

= Server detection (autodiscovery) =

Finds the mail server settings for an email address. It runs when you click "Detect now", or when you enter an address while the Autodiscovery switch is on. The switch is off unless you allowed the automatic search in the setup assistant or in the settings. Only the domain of the address is used, never the full address. It is looked up at the domain itself (autoconfig files), in DNS and in the Mozilla provider database (autoconfig.thunderbird.net), and the plugin then connects to the mail server found to check it. Mozilla terms: https://www.mozilla.org/about/legal/terms/mozilla/ Privacy: https://www.mozilla.org/privacy/

= Blocklists =

Used only when you run the domain check. The addresses of your web and mail server and the checked domain are looked up by DNS.

* **Spamhaus**. Terms: https://www.spamhaus.org/blocklists/dnsbl-fair-use-policy/ Privacy: https://www.spamhaus.org/privacy-notice/
* **SpamCop** (Cisco). Description: https://www.spamcop.net/fom-serve/cache/297.html Privacy: https://www.cisco.com/c/en/us/about/legal/privacy-full.html
* **PSBL**. Information and terms: https://psbl.org/

= Failure notifications =

Only if you enter a channel. When an email fails, its subject, the shortened recipient address and the error message are sent to the channels you entered. The Microsoft Teams message names the Adaptive Cards format (adaptivecards.io) as a text identifier; nothing is requested from that address.

* **Slack**. Terms: https://slack.com/main-services-agreement Privacy: https://slack.com/trust/privacy/privacy-policy
* **Microsoft Teams**. Terms: https://www.microsoft.com/servicesagreement Privacy: https://www.microsoft.com/privacy/privacystatement
* **Discord**. Terms: https://discord.com/terms Privacy: https://discord.com/privacy
* **Twilio** (api.twilio.com, SMS). Terms: https://www.twilio.com/en-us/legal/tos Privacy: https://www.twilio.com/en-us/legal/privacy
* **Your own webhook address**. Terms and privacy: those of the operator you choose.

== Installation ==

1. Install and activate the plugin.
2. Open **Kistenstein Mail > Connections**, import your old settings or choose your provider.
3. Send a test email, then deactivate your previous mail plugin.

== Frequently Asked Questions ==

= Does "Sent" mean the email arrived? =

It means the mail server or provider accepted it.

= What personal data is stored? =

The log stores recipients, subjects and, unless you switch it off, the content. IP address, user agent and referrer are only recorded if you switch this on. You can shorten IP addresses and set how long entries are kept.

= Is the plugin translated? =

Translations are provided through translate.wordpress.org.

== Changelog ==

= 3.3.1 =
* First release in the plugin directory
