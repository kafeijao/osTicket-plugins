<?php

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.signal.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.thread.php';
require_once INCLUDE_DIR . 'class.email.php';
require_once INCLUDE_DIR . 'class.format.php';
require_once 'config.php';

/** Posts a Discord embed to a webhook when tickets are created or replied to */
class DiscordPlugin extends Plugin {

    var $config_class = 'DiscordPluginConfig';

    /** Per-ticket buffer of what happened this request, keyed by ticket id */
    var $pending = array();

    /** Guards against registering the end-of-request flush more than once */
    var $flushRegistered = false;

    /** One webhook per install, so a single instance is enough */
    function isMultiInstance() {
        return false;
    }

    /** Reads the settings once and wires the signal handlers to them */
    function bootstrap() {
        // Grab the settings here: osTicket clears the side-loaded instance config right after
        // bootstrapping, so the handlers must close over plain values instead of reading it later
        $c = $this->getConfig();
        $settings = array(
            'webhook'   => trim((string) $c->get('webhook-url')),
            'botName'   => $c->get('bot-name') ?: 'osTicket',
            'botAvatar' => trim((string) $c->get('bot-avatar')),
            'maxBody'   => max(1, (int) ($c->get('max-body') ?: 400)),
            'colors'    => array(
                'new'      => $c->get('color-new')      ?: '2ecc71',
                'user'     => $c->get('color-user')     ?: '3498db',
                'agent'    => $c->get('color-agent')    ?: '9b59b6',
                'note'     => $c->get('color-note')     ?: '95a5a6',
                'closed'   => $c->get('color-closed')   ?: 'e74c3c',
                'reopened' => $c->get('color-reopened') ?: 'f1c40f',
                'resolved' => $c->get('color-resolved') ?: '1abc9c',
                'deleted'  => $c->get('color-deleted')  ?: '992d22',
                'status'   => $c->get('color-status')   ?: 'e67e22',
            ),
            'on'        => array(
                'new'     => (bool) $c->get('notify-new-ticket'),
                'user'    => (bool) $c->get('notify-user-reply'),
                'agent'   => (bool) $c->get('notify-agent-reply'),
                'note'    => (bool) $c->get('notify-note'),
                'status'  => (bool) $c->get('notify-status'),
                'deleted' => (bool) $c->get('notify-deleted'),
            ),
        );

        Signal::connect('ticket.created', function ($ticket, $data = null) use ($settings) {
            $this->onNewTicket($ticket, $settings);
        });
        Signal::connect('threadentry.created', function ($entry, $data = null) use ($settings) {
            $this->onThreadEntry($entry, $settings);
        });
        Signal::connect('model.updated', function ($model, $data = null) use ($settings) {
            $this->onStatusChange($model, $data, $settings);
        });
        Signal::connect('model.deleted', function ($model, $data = null) use ($settings) {
            $this->onDeleted($model, $settings);
        });
    }

    /** Handles a brand new ticket by posting its opening message */
    function onNewTicket($ticket, $settings) {
        if (!$settings['on']['new'] || !$ticket instanceof Ticket)
            return;

        $first = $ticket->getMessages()->first();
        $body  = $first ? $this->trimText($first->getBody()->getSearchable(), $settings['maxBody'])
                        : $this->trimText('', $settings['maxBody']);
        $poster = array(
            'name'  => (string) $ticket->getName(),
            'email' => (string) $ticket->getEmail(),
        );

        $this->buffer($ticket, 'new', __('New ticket'), $poster, $body, $settings);
    }

    /** Handles a reply or internal note added to an existing ticket */
    function onThreadEntry($entry, $settings) {
        if (!$entry instanceof ThreadEntry)
            return;

        // Only ticket threads, ignore tasks and anything else that uses threads
        $thread = $entry->getThread();
        if (!$thread || $thread->getObjectType() != 'T')
            return;
        $ticket = Ticket::lookup($thread->getObjectId());
        if (!$ticket instanceof Ticket)
            return;

        if ($entry instanceof NoteThreadEntry) {
            if (!$settings['on']['note'])
                return;
            $event  = 'note';
            $prefix = __('Internal note');
            $email  = ($staff = $entry->getStaff()) ? $staff->getEmail() : '';
        } else {
            // The very first message is the ticket itself, and ticket.created already covered it
            if ($entry instanceof MessageThreadEntry
                    && ($first = $ticket->getMessages()->first())
                    && $first->getId() == $entry->getId())
                return;

            if ($entry->getStaffId() > 0) {
                if (!$settings['on']['agent'])
                    return;
                $event  = 'agent';
                $prefix = __('Our reply');
                $email  = ($staff = $entry->getStaff()) ? $staff->getEmail() : '';
            } else {
                if (!$settings['on']['user'])
                    return;
                $event  = 'user';
                $prefix = __('User reply');
                $email  = ($user = $entry->getUser()) ? $user->getEmail() : $ticket->getEmail();
            }
        }

        $poster = array('name' => (string) $entry->getName(), 'email' => (string) $email);
        $body   = $this->trimText($entry->getBody()->getSearchable(), $settings['maxBody']);

        $this->buffer($ticket, $event, $prefix, $poster, $body, $settings);
    }

    /** Handles a ticket status change, giving close, reopen and resolve their own kind of post */
    function onStatusChange($model, $data, $settings) {
        if (!$settings['on']['status'] || !$model instanceof Ticket)
            return;

        // model.updated fires on every save, so only act when the status field actually moved
        $dirty = (is_array($data) && isset($data['dirty'])) ? $data['dirty'] : array();
        if (!array_key_exists('status_id', $dirty))
            return;

        $newStatus = $model->getStatus();
        $newState  = $newStatus ? $newStatus->getState() : '';
        $newName   = $newStatus ? (string) $newStatus->getName() : '';

        // dirty holds the previous value, so we can tell a reopen from a plain open
        $old       = $dirty['status_id'] ? TicketStatus::lookup($dirty['status_id']) : null;
        $oldState  = $old ? $old->getState() : '';

        // "Resolved" is a status name, not a state, so match it before the generic closed case
        if (stripos($newName, 'resolv') !== false) {
            $event = 'resolved'; $prefix = __('Ticket resolved');
        } elseif ($newState === 'open' && $oldState !== '' && $oldState !== 'open') {
            $event = 'reopened'; $prefix = __('Ticket reopened');
        } elseif ($newState === 'closed') {
            $event = 'closed'; $prefix = __('Ticket closed');
        } elseif ($newState === 'archived') {
            $event = 'status'; $prefix = __('Ticket archived');
        } else {
            $event = 'status'; $prefix = __('Status changed');
        }

        // A reply in the same action already carries the new status, so this only turns into a
        // separate post when nothing higher priority happened to the ticket (see buffer ranking)
        $this->buffer($model, $event, $prefix, $this->currentActor($model), '', $settings);
    }

    /** Handles a ticket being deleted, snapshotting it since the row is already gone */
    function onDeleted($model, $settings) {
        if (!$settings['on']['deleted'] || !$model instanceof Ticket)
            return;

        $this->buffer($model, 'deleted', __('Ticket deleted'), $this->currentActor($model), '', $settings);
    }

    /** Records an event for a ticket, keeping the most important one and flushing at request end */
    private function buffer($ticket, $event, $prefix, $poster, $body, $settings) {
        $ticketId = $ticket->getId();
        if ($settings['webhook'] === '' || !$ticketId)
            return;

        // Higher wins when several things happen to one ticket in the same request
        static $rank = array(
            'status' => 1, 'closed' => 1, 'reopened' => 1, 'resolved' => 1,
            'note' => 2, 'user' => 3, 'agent' => 3, 'new' => 4, 'deleted' => 5,
        );
        if (isset($this->pending[$ticketId])
                && $rank[$this->pending[$ticketId]['event']] >= $rank[$event])
            return;

        $this->pending[$ticketId] = array(
            'event'   => $event,
            'prefix'  => $prefix,
            'poster'  => $poster,
            'body'    => $body,
            // Snapshot the ticket now: for a delete the row is already gone by flush time
            'context' => $this->ticketContext($ticket),
        );

        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            register_shutdown_function(array($this, 'flush'), $settings);
        }
    }

    /** Sends one post per buffered ticket after the request, reading the final ticket state */
    function flush($settings) {
        global $ost;

        $pending = $this->pending;
        $this->pending = array();

        foreach ($pending as $ticketId => $item) {
            try {
                $context = $item['context'];
                // Re-read the ticket so the status is the final one, except for a delete where the
                // ticket no longer exists and the snapshot taken at signal time is all we have
                if ($item['event'] !== 'deleted' && ($ticket = Ticket::lookup($ticketId)))
                    $context = $this->ticketContext($ticket);

                $payload = $this->buildPayload($context, $item['event'], $item['prefix'],
                    $item['poster'], $item['body'], $settings);
                $this->post($settings['webhook'], $payload);
            } catch (Throwable $e) {
                if ($ost)
                    $ost->logError('Discord Notifier', $e->getMessage(), false);
            }
        }
    }

    /** Snapshots the ticket details the embed needs, so a post survives a later delete */
    private function ticketContext($ticket) {
        global $cfg;

        return array(
            'id'      => $ticket->getId(),
            'number'  => (string) $ticket->getNumber(),
            'subject' => (string) $ticket->getSubject(),
            'url'     => $cfg->getUrl() . 'scp/tickets.php?id=' . $ticket->getId(),
            'status'  => $ticket->getStatus() ? (string) $ticket->getStatus()->getName() : '',
            'to'      => $this->systemEmail($ticket),
        );
    }

    /** The system email the ticket landed on, falling back to the department email */
    private function systemEmail($ticket) {
        if ($ticket->email_id && ($email = Email::lookup($ticket->email_id)))
            return (string) $email->getEmail();

        if (($dept = $ticket->getDept()) && ($email = $dept->getEmail()))
            return (string) $email->getEmail();

        return '';
    }

    /** Best guess at who took the action, favouring the logged-in agent then the ticket owner */
    private function currentActor($ticket) {
        global $thisstaff;

        if ($thisstaff)
            return array('name' => (string) $thisstaff->getName(), 'email' => (string) $thisstaff->getEmail());

        return array('name' => (string) $ticket->getName(), 'email' => (string) $ticket->getEmail());
    }

    /** Turns the ticket snapshot and event into the JSON body Discord expects */
    private function buildPayload($context, $event, $prefix, $poster, $body, $settings) {
        global $cfg;

        $ticketUrl = $context['url'];
        $avatar    = $this->gravatar($poster['email']);
        $title     = $this->trimTitle(sprintf('%s: #%s %s', $prefix, $context['number'],
            $context['subject']));

        $status = $context['status'];
        $sentTo = $context['to'];

        // Author line shows the email first, then the name: "someone@x.com - Jane Doe". It is plain
        // text in the embed so nothing here turns into a clickable mailto link
        $glue       = ($poster['email'] !== '' && $poster['name'] !== '') ? ' - ' : '';
        $authorName = trim($poster['email'] . $glue . $poster['name']);
        if ($authorName === '')
            $authorName = __('Unknown');

        $fields = array();
        if ($status !== '')
            $fields[] = array('name' => __('Status'), 'value' => $status, 'inline' => true);
        if ($sentTo !== '')
            $fields[] = array('name' => __('To'), 'value' => $sentTo, 'inline' => true);

        $embed = array(
            'title'     => $title,
            'type'      => 'rich',
            'url'       => $ticketUrl,
            'color'     => hexdec($settings['colors'][$event] ?: '95a5a6'),
            'timestamp' => date('c'),
            'author'    => array(
                'name'     => $authorName,
                'icon_url' => $avatar,
            ),
            'fields'    => $fields,
            'footer'    => array('text' => trim($cfg->getTitle() . ' - ' . $cfg->getUrl(), ' -')),
        );

        // A status-only post carries no message body, so skip the description rather than show a filler
        if ($body !== '')
            $embed['description'] = $body;

        $payload = array('username' => $settings['botName'], 'embeds' => array($embed));
        if ($settings['botAvatar'] !== '')
            $payload['avatar_url'] = $settings['botAvatar'];

        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Fires the webhook over cURL and logs any non-success response */
    private function post($url, $payload) {
        global $ost;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
        ));

        $result = curl_exec($ch);
        $code   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        // Discord answers with 204 No Content on success, so treat anything outside 2xx as a failure
        if ($result === false || $code < 200 || $code >= 300) {
            if ($ost)
                $ost->logWarning('Discord Notifier',
                    sprintf('Webhook post failed (HTTP %d) %s', $code, $error), false);
        }
    }

    /** Collapses the text to a single readable snippet no longer than the limit */
    private function trimText($text, $max) {
        $text = trim((string) $text);
        if ($text === '')
            return __('(no message body)');
        if (mb_strlen($text) > $max)
            $text = rtrim(mb_substr($text, 0, $max - 1)) . "\xE2\x80\xA6";
        return $text;
    }

    /** Keeps the embed title within Discord's 256 character cap */
    private function trimTitle($title) {
        $title = trim((string) $title);
        if (mb_strlen($title) > 256)
            $title = rtrim(mb_substr($title, 0, 255)) . "\xE2\x80\xA6";
        return $title;
    }

    /** Builds a Gravatar URL from the email, which serves a friendly default when none exists */
    private function gravatar($email, $size = 80) {
        $hash = md5(strtolower(trim((string) $email)));
        return sprintf('https://www.gravatar.com/avatar/%s?s=%d&d=mp', $hash, $size);
    }
}
