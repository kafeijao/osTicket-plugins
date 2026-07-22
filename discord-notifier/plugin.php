<?php

return array(
    'id'          => 'osticket:discord-notifier',
    'version'     => '1.1',
    'ost_version' => '1.17',                       // Needs the modern plugin + signal system
    'name'        => 'Discord Notifier',
    'author'      => 'kafeijao',
    'description' => 'Posts a Discord embed to a webhook whenever a ticket is created or replied to.',
    'url'         => 'https://github.com/kafeijao/osTicket-plugins/discord-notifier',
    'plugin'      => 'discord.php:DiscordPlugin',
);
