<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Renderer\Renderer;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\Subscription\SubscriptionUrlFactory;
use RuntimeException;
use WP_HTML_Tag_Processor;

final class Letter
{
    private array $parts;

    public function __construct(private NewsletterEntity $mail)
    {
        $this->parts = ContainerWrapper::getInstance()->get(Renderer::class)->render($mail);
        if (!is_string($this->parts['html'] ?? null) || !is_string($this->parts['text'] ?? null)
            || !str_contains($this->parts['html'], '[link:subscription_unsubscribe_url]')) {
            throw new RuntimeException('Die Vorlage enthält keinen nutzbaren Abmeldelink.');
        }
    }

    public function forSubscriber(SubscriberEntity $subscriber): array
    {
        $codes = clone ContainerWrapper::getInstance()->get(Shortcodes::class);
        $codes->setNewsletter($this->mail);
        $codes->setSubscriber($subscriber);
        $codes->setQueue(null);
        if (method_exists($codes, 'setWpUserPreview')) {
            $codes->setWpUserPreview(false);
        }
        $subject = $codes->replace($this->mail->getSubject(), null, null, true);
        $html = $codes->replace($this->parts['html']);
        $text = $codes->replace($this->parts['text'], null, null, true);
        foreach ([$subject, $html, $text] as $content) {
            if (!is_string($content) || trim(wp_strip_all_tags($content)) === ''
                || preg_match('/\[[a-z][a-z0-9_-]*:[^\]]*\]/i', html_entity_decode($content))) {
                throw new RuntimeException('Inhalt fehlt oder ein Platzhalter blieb offen.');
            }
        }
        $urls = SubscriptionUrlFactory::getInstance();
        $confirm = $urls->getConfirmUnsubscribeUrl($subscriber);
        $unsubscribe = $urls->getUnsubscribeUrl($subscriber);
        foreach (['confirm_unsubscribe' => $confirm, 'unsubscribe' => $unsubscribe] as $action => $url) {
            if (!is_string($url) || !str_starts_with($url, trailingslashit(home_url()))
                || !filter_var($url, FILTER_VALIDATE_URL) || !str_contains($url, 'data=')) {
                throw new RuntimeException('MailPoet konnte keinen persönlichen Abmeldelink erzeugen.');
            }
            parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $query);
            $target = \MailPoet\Router\Router::decodeRequestData($query['data'] ?? '');
            if (($query['action'] ?? '') !== $action || ($target['email'] ?? '') !== $subscriber->getEmail()
                || !hash_equals($subscriber->getLinkToken(), (string)($target['token'] ?? ''))) {
                throw new RuntimeException('Der Abmeldelink gehört nicht zum gewählten Kontakt.');
            }
        }
        $parser = new WP_HTML_Tag_Processor($html);
        $found = false;
        while ($parser->next_tag('a')) {
            $href = $parser->get_attribute('href');
            if ($href === null && $parser->get_attribute('name')) {
                continue;
            }
            if (!is_string($href) || !preg_match('~^(?:https?://[^\s]+|mailto:\S+|tel:\S+|#[^\s]+)$~iD', $href)) {
                throw new RuntimeException('Die Nachricht enthält einen unvollständigen Link.');
            }
            $found = $found || $href === $confirm;
        }
        if (!$found || $parser->paused_at_incomplete_token()) {
            throw new RuntimeException('Die persönliche Abmeldung fehlt in der Nachricht.');
        }
        if (!str_contains($text, $confirm)) {
            $text .= "\n\nAbmelden <" . $confirm . '>';
        }
        return compact('subject', 'html', 'text', 'unsubscribe');
    }
}
