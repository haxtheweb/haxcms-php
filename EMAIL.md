# Setting up email

HAX sends email through a mail server you already have. Until you set one up it sends nothing, and everything else works as usual.

What it sends:

- **Sign-in links**, for someone who confirmed an email address in My Settings and asks for a link on the sign-in screen.
- **Codes** that confirm those addresses.
- **What plugins send**, such as Forms telling a site's owner about a new submission. A plugin only writes to the addresses saved in its settings.
- **A test**, when you ask for one.

HAX does not use PHP's `mail()` or a mail program on the server. Mail sent that way is often dropped or marked as spam, with nothing to say so.

## 1. Get an SMTP account

Use one of these:

- your organization's mail server (ask IT for an account that an application can send with),
- your web host's mail server, if it gives you a mailbox,
- a mail delivery service. Most let you create an SMTP user name and password for one application.

You need the server's name, its port, a user name and a password, and an address you may send from. Use an account made for HAX, not your own mailbox's password, so you can turn it off without locking yourself out.

## 2. Enter it in HAX

Open the workbench, then the system settings, then **Email**:

| Field                  | What to enter                                                                              |
| ---------------------- | ------------------------------------------------------------------------------------------ |
| Server                 | Such as `smtp.example.com`                                                                 |
| Port and Security      | 587 with STARTTLS, or 465 with TLS. "None" is only for a server that needs no password     |
| User name and Password | From step 1. The password is stored on the server and never shown again                    |
| From address           | The address messages come from. It has to be one the mail server lets this account send as |
| From name              | What people see beside it. Empty uses this HAX's address                                   |
| Reply-to address       | Optional, where replies go                                                                 |
| Address of this HAX    | What links in messages start with, such as `https://hax.example.com/`                      |

If you change the server, port or user name, enter the password again. HAX only gives a password to the server it was entered for.

Save, then press **Send a test**. It goes to your own confirmed address, or to the From address if you have none. Check that it arrived and that it is not in the spam folder.

**Through a plugin instead.** A plugin can send through a mail service of its own, without SMTP. Once one is on for the whole HAX, **Send through** appears at the top: pick the plugin, and enter its key in the plugin's own settings. It then sends everything, sign-in links included, so pick one you trust with them. If you turn the plugin off, HAX sends nothing until you turn it on again or pick the mail server. To write such a plugin, see section 4c of the [plugin spec](https://github.com/haxtheweb/haxcms-plugins/blob/main/spec/13-backend-platform-contract.md).

On HAXiam the person who runs the instance sets this in its config instead: see [HAXiam's README](https://github.com/haxtheweb/HAXiam#mail).

## 3. Add SPF, DKIM and DMARC

These are DNS records on the domain of your From address. They tell other mail servers that your mail is really yours. Without them messages can arrive as spam, or not at all. HAX cannot add them: whoever manages the domain's DNS does. If you send from your organization's own domain through its own server, they are probably there already.

**SPF** lists the servers that may send for the domain. It is a TXT record on the domain itself:

```
example.com.   TXT   "v=spf1 include:spf.mailprovider.example ~all"
```

Your provider's documentation has the exact `include:`. A domain may have only one SPF record. If there is one, add the `include:` to it; a second record breaks both.

**DKIM** is a signature the mail server puts on each message. You turn it on at the mail provider, which gives you one or more records to add:

```
selector1._domainkey.example.com.   TXT   "v=DKIM1; k=rsa; p=MIIBIjANBg..."
```

HAX does not sign messages itself; the mail server does.

**DMARC** says what to do with mail that passes neither check for your domain. Start by only asking for reports:

```
_dmarc.example.com.   TXT   "v=DMARC1; p=none; rua=mailto:postmaster@example.com"
```

When the reports show that all your real mail passes, change `p=none` to `p=quarantine`, and later to `p=reject`. This covers everything sent from the domain, not only HAX, so agree on it with whoever else sends mail from it.

To check them, send a test from HAX to an account at another provider and open the message's full headers ("Show original" in Gmail). `Authentication-Results` should say `spf=pass`, `dkim=pass` and `dmarc=pass`.

## Languages

Sign-in links, codes and tests are in the language the person's screen was in when they asked. A plugin's messages are in the site's language, if the plugin has been translated. Anything else is in English.

## When something does not arrive

- **"The mail server refused the user name or password."** Many providers want a password made for one application, not the one you sign in with.
- **"The mail server could not be reached over a secure connection."** Port and security do not match (587 is STARTTLS, 465 is TLS), or the server's certificate is not valid for its name.
- **"The mail server could not be reached."** Many hosts block outgoing mail ports. Port 25 is the one most often blocked, so use 587, and ask your host if that fails too.
- **"The mail server refused the message."** Usually the From address is not one this account may send as.
- **"The plugin that sends email could not send it."** Its key is wrong or missing, or its service could not be reached. The plugin's own settings are under Plugins.
- **The test was sent but is not there.** Look in spam, then check step 3.
- **"Too many messages were sent."** In 15 minutes HAX sends one address at most 3 of each of its own messages (links, codes, tests), and 60 in all. Plugins have a limit of their own: 10 to one address and 60 in all.
- **No "Email me a sign-in link" on the sign-in screen.** It shows once email is set up and someone has confirmed an address in My Settings. An address given while installing still has to be confirmed there: HAX suggests it and sends nothing to it until then. The bell in the workbench says what is left to do.

A plugin's message that can't be sent waits on the server and is tried again for up to three days, after 5 minutes at first and then less often. At most 200 wait. While any do, **System Settings, Scheduled jobs** shows "Send email that is waiting" with what went wrong, and **Run now** tries at once. Turning mail off throws them away. HAX's own messages (links, codes, tests) are never kept.
