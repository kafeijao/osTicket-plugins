# Discord Notifier for osTicket

Posts a message to a Discord channel every time a ticket is created or gets a reply. Each post is an
embed showing the sender's name and avatar, the subject, a short preview of the message, the current
status, the address the ticket was sent to, and a link straight to the ticket.

Built and tested against osTicket v1.18. It needs v1.17 or newer, since it relies on the current plugin
and signal system.

## What you get

Every event shows up as its own colored embed:

- New ticket (green)
- Reply from a customer (blue)
- Reply from an agent (purple)
- Internal note (grey)
- Ticket closed (red), reopened (yellow), resolved (teal), or archived and other changes (orange)
- Ticket deleted (dark red)

Each type can be turned on or off, and every color is configurable. The message preview is plain text
only: images, links, and formatting are stripped out, and long messages are cut short so the embed stays
compact.

Everything that happens to a ticket in one action is collapsed into a single post that reflects the final
state. So replying and closing at the same time gives you one reply post that already shows the ticket as
closed, not a reply post followed by a separate status post.

## Install

1. Copy the `discord-notifier` folder into your osTicket install under `include/plugins/`, so you end up
   with `include/plugins/discord-notifier/plugin.php`.
2. In the staff panel go to **Admin Panel > Manage > Plugins**.
3. Click **Add New Plugin**, find **Discord Notifier** in the list, and install it.
4. Open the plugin, click **Add New Instance**, fill in the settings (see below), tick **Enabled**, and
   save.
5. Back on the plugin list, make sure the plugin itself is set to **Active**.

That is it. No build step and no extra libraries: it uses cURL, which osTicket already requires.

## Get a Discord webhook

1. In Discord, open the channel you want the posts to land in.
2. Click the gear next to the channel name to open **Edit Channel**.
3. Go to **Integrations > Webhooks > New Webhook**.
4. Give it a name, pick the channel, and click **Copy Webhook URL**.
5. Paste that URL into the plugin's **Webhook URL** setting.

The URL looks like `https://discord.com/api/webhooks/123456789/AbCdEf...`.

## Settings

**Discord Webhook**

- **Webhook URL** (required): the webhook you copied from Discord.
- **Bot name**: the name the posts appear under. Defaults to `osTicket`.
- **Bot avatar URL**: an optional picture for the bot. Leave it blank to use whatever the webhook is set
  to in Discord.

**What to post**

- **New tickets**: post when a ticket is opened.
- **Customer replies**: post when the person who opened the ticket replies.
- **Agent replies**: post when one of your agents replies.
- **Internal notes**: post staff-only notes. These are private by nature, so turn this off if you do not
  want them showing up in Discord.
- **Status changes**: post when a ticket is closed, reopened, resolved, or archived on its own. Close,
  reopen, and resolve each get their own color. When a reply changes the status at the same time, it
  stays a single reply post that shows the new status, whether this is on or off.
- **Deletions**: post when a ticket is deleted. The post is built from a snapshot taken as the ticket is
  removed, since the ticket no longer exists afterward.

**Look and feel**

- **Max message length**: how many characters of the message body to show before cutting it off.
  Defaults to 400.
- **Color: ...**: the hex color of the stripe down the left of each embed, one per event type. Use a
  6-digit hex value like `2ecc71`. A leading `#` is fine.

## The sender picture

The avatar next to each post comes from [Gravatar](https://gravatar.com), matched on the sender's email.
If they have a Gravatar it shows up, and if they do not, Gravatar serves a clean generated picture
instead. Nothing to set up.

## Troubleshooting

Nothing shows up in Discord:

- Check the plugin is **Active** and the instance is **Enabled**.
- Check the event you are testing is ticked in **What to post**.
- Paste the webhook URL into a browser: a bare webhook URL returns a small chunk of JSON, not an error.

When a post fails to send, the plugin does not interrupt the ticket. It writes the reason to
**Admin Panel > Dashboard > System Logs** instead, so start there if something looks off.

## Notes

- Only one webhook is supported per install by design. If you need posts in several channels, a Discord
  webhook can be pointed at one channel, so pick the channel that makes sense as your feed.
- The ticket link points at the staff panel (`scp/tickets.php`), so it is meant for your agents.
