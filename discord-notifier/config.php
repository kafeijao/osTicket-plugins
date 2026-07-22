<?php

require_once INCLUDE_DIR . 'class.plugin.php';

/// Admin settings form for the Discord Notifier plugin
class DiscordPluginConfig extends PluginConfig {

    /// Returns the gettext helpers, with a fallback for osTicket older than v1.9.4
    static function translate() {
        if (!method_exists('Plugin', 'translate')) {
            return array(
                function ($x) { return $x; },
                function ($x, $y, $n) { return $n != 1 ? $y : $x; },
            );
        }
        return Plugin::translate('discord-notifier');
    }

    /// Builds the settings shown on the plugin instance page
    function getOptions() {
        list($__, $_N) = self::translate();

        return array(
            'webhook-section' => new SectionBreakField(array(
                'label' => $__('Discord Webhook'),
                'hint'  => $__('Create a webhook in your Discord channel (Channel settings, Integrations, '
                    . 'Webhooks) and paste its URL here'),
            )),
            'webhook-url' => new TextboxField(array(
                'label'         => $__('Webhook URL'),
                'required'      => true,
                'hint'          => $__('Looks like https://discord.com/api/webhooks/000/xxxx'),
                'configuration' => array('size' => 90, 'length' => 250),
            )),
            'bot-name' => new TextboxField(array(
                'label'         => $__('Bot name'),
                'hint'          => $__('Name the message shows up under in Discord'),
                'default'       => 'osTicket',
                'configuration' => array('size' => 40, 'length' => 80),
            )),
            'bot-avatar' => new TextboxField(array(
                'label'         => $__('Bot avatar URL'),
                'hint'          => $__('Optional picture for the bot. Leave blank to use the webhook default'),
                'configuration' => array('size' => 90, 'length' => 250),
            )),

            'events-section' => new SectionBreakField(array(
                'label' => $__('What to post'),
            )),
            'notify-new-ticket' => new BooleanField(array(
                'label'         => $__('New tickets'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post when a ticket is created')),
            )),
            'notify-user-reply' => new BooleanField(array(
                'label'         => $__('Customer replies'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post when the customer replies to a ticket')),
            )),
            'notify-agent-reply' => new BooleanField(array(
                'label'         => $__('Agent replies'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post when one of your agents replies')),
            )),
            'notify-note' => new BooleanField(array(
                'label'         => $__('Internal notes'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post staff-only internal notes. These are private, '
                    . 'turn this off to keep them out of Discord')),
            )),
            'notify-status' => new BooleanField(array(
                'label'         => $__('Status changes'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post when a ticket is closed, reopened, resolved '
                    . 'or archived on its own. A reply that also changes the status stays a single post')),
            )),
            'notify-deleted' => new BooleanField(array(
                'label'         => $__('Deletions'),
                'default'       => true,
                'configuration' => array('desc' => $__('Post when a ticket is deleted')),
            )),

            'look-section' => new SectionBreakField(array(
                'label' => $__('Look and feel'),
            )),
            'max-body' => new TextboxField(array(
                'label'         => $__('Max message length'),
                'hint'          => $__('Longest bit of the ticket body to show, in characters'),
                'default'       => '400',
                'configuration' => array('size' => 6, 'length' => 5),
            )),
            'color-new' => new TextboxField(array(
                'label'         => $__('Color: new ticket'),
                'hint'          => $__('Hex color for the embed stripe, e.g. 2ecc71'),
                'default'       => '2ecc71',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-user' => new TextboxField(array(
                'label'         => $__('Color: customer reply'),
                'default'       => '3498db',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-agent' => new TextboxField(array(
                'label'         => $__('Color: agent reply'),
                'default'       => '9b59b6',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-note' => new TextboxField(array(
                'label'         => $__('Color: internal note'),
                'default'       => '95a5a6',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-closed' => new TextboxField(array(
                'label'         => $__('Color: closed'),
                'default'       => 'e74c3c',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-reopened' => new TextboxField(array(
                'label'         => $__('Color: reopened'),
                'default'       => 'f1c40f',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-resolved' => new TextboxField(array(
                'label'         => $__('Color: resolved'),
                'default'       => '1abc9c',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-deleted' => new TextboxField(array(
                'label'         => $__('Color: deleted'),
                'default'       => '992d22',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
            'color-status' => new TextboxField(array(
                'label'         => $__('Color: other status change'),
                'hint'          => $__('Used for archived and any other status change'),
                'default'       => 'e67e22',
                'configuration' => array('size' => 8, 'length' => 6),
            )),
        );
    }

    /// Validates the webhook URL and normalizes the colors before saving
    function pre_save(&$config, &$errors) {
        list($__, $_N) = self::translate();

        $url = trim($config['webhook-url']);
        if (!preg_match('#^https://(discord(app)?\.com)/api/webhooks/#i', $url)) {
            $msg = $__('That does not look like a Discord webhook URL');
            $errors['webhook-url'] = $msg;
            $this->getForm()->getField('webhook-url')->addError($msg);
        }
        $config['webhook-url'] = $url;

        // Strip a leading # so both "#2ecc71" and "2ecc71" work
        $colorKeys = array('color-new', 'color-user', 'color-agent', 'color-note',
            'color-closed', 'color-reopened', 'color-resolved', 'color-deleted', 'color-status');
        foreach ($colorKeys as $key) {
            $hex = ltrim(trim($config[$key]), '#');
            if ($hex !== '' && !preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
                $msg = $__('Use a 6-digit hex color like 2ecc71');
                $errors[$key] = $msg;
                $this->getForm()->getField($key)->addError($msg);
            }
            $config[$key] = $hex;
        }

        if ((int) $config['max-body'] < 1)
            $config['max-body'] = 400;

        return count($errors) === 0;
    }
}
