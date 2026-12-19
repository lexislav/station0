<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\Roles;

/**
 * E-mails of the review workflow (0.52), sent for the content events the
 * admin controllers dispatch:
 *
 *   page.submitted / collection.item.submitted ⇒ every reviewer (an active
 *     admin account that may publish and may open the entry — its group /
 *     page / collection roles), never the one who submitted it;
 *   page.approved / page.returned (+ collection variants) ⇒ the author
 *     (`CreatedBy:`) unless they did it themselves; a return carries the note.
 *
 * Texts: admin lang `email_review_*`. Never throws: a failure is logged
 * (`app.log`) and dropped. Web requests send after the response (Bootstrap
 * wires it as an Events listener through AfterResponse).
 */
final class ReviewNotice
{
    public const KINDS = ['submitted', 'approved', 'returned'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly MailerService $mailer,
        private readonly array $rolesMap,
        /** @var list<string> roles that enter the admin (expanded `admin.roles`) */
        private readonly array $adminRoles,
        /** @var \Closure(list<string>): NavGroups access rules for an account holding these roles */
        private readonly \Closure $groupsFor,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $lang = [],
        private readonly string $siteName = '',
        /** Absolute admin URL (base URL + admin path), for the links. */
        private readonly string $adminUrl = '',
    ) {}

    /** @param string $event e.g. `page.submitted`, `collection.item.returned` */
    public function send(string $event, array $payload): void
    {
        $kind = substr($event, (int) strrpos($event, '.') + 1);
        if (!in_array($kind, self::KINDS, true)) {
            return;
        }
        try {
            $isPage = str_starts_with($event, 'page.');
            $by     = (int) ($payload['by'] ?? 0);
            $title  = (string) ($payload['title'] ?? '');
            $url    = $this->editUrl($isPage, $payload);
            $actor  = $this->nameOf($by);

            $recipients = $kind === 'submitted'
                ? $this->reviewers($isPage, $payload, $by)
                : $this->author($payload, $by);
            if ($recipients === []) {
                return;
            }

            $site    = $this->siteName !== '' ? $this->siteName : 'Station0';
            // A pending revision of live content (0.57) has its own wording.
            $prefix  = !empty($payload['revision']) ? 'email_revision_' : 'email_review_';
            $subject = sprintf($this->t($prefix . $kind . '_subject'), $title) . ' – ' . $site;
            $body    = '<p>' . htmlspecialchars(sprintf($this->t($prefix . $kind . '_intro'), $title, $actor)) . '</p>';
            $note    = trim((string) ($payload['note'] ?? ''));
            if ($kind === 'returned' && $note !== '') {
                $body .= '<p><strong>' . htmlspecialchars($this->t('email_review_note')) . '</strong><br>'
                    . nl2br(htmlspecialchars($note)) . '</p>';
            }
            if ($url !== '') {
                $body .= '<p>' . htmlspecialchars($this->t('email_review_open')) . '<br><a href="'
                    . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>';
            }
            foreach ($recipients as $email) {
                try {
                    $this->mailer->send($email, $subject, $body);
                } catch (\Throwable $e) {
                    $this->logger?->warning('Review notice not sent: ' . $e->getMessage(), ['event' => $event]);
                }
            }
            $this->logger?->info('Review notice sent', ['event' => $event, 'recipients' => count($recipients)]);
        } catch (\Throwable $e) {
            $this->logger?->warning('Review notice not sent: ' . $e->getMessage(), ['event' => $event]);
        }
    }

    /**
     * Active accounts that may publish and may open the entry.
     *
     * @return list<string> e-mail addresses
     */
    private function reviewers(bool $isPage, array $payload, int $by): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT id, email, roles_mask, status FROM users')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['id'] === $by || (int) $row['status'] !== 0 || (string) $row['email'] === '') {
                continue;
            }
            $held = array_keys(array_filter($this->rolesMap, fn (int $mask): bool => ((int) $row['roles_mask'] & $mask) === $mask));
            if (array_intersect($held, $this->adminRoles) === [] || !Roles::mayPublish($held, $this->rolesMap)) {
                continue;
            }
            $groups = ($this->groupsFor)($held);
            $open   = $isPage
                ? $groups->canAccessPage((string) ($payload['path'] ?? '/'))
                : $groups->canAccessCollection((string) ($payload['collection'] ?? ''));
            if ($open) {
                $out[] = (string) $row['email'];
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private function author(array $payload, int $by): array
    {
        $author = (int) ($payload['created_by'] ?? 0);
        if ($author <= 0 || $author === $by) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT email FROM users WHERE id = ? AND status = 0');
        $stmt->execute([$author]);
        $email = (string) $stmt->fetchColumn();
        return $email !== '' ? [$email] : [];
    }

    private function nameOf(int $id): string
    {
        if ($id <= 0) {
            return '?';
        }
        $stmt = $this->pdo->prepare('SELECT username, email FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim((string) ($row['username'] ?? ''));
        return $name !== '' ? $name : ((string) ($row['email'] ?? '') ?: '?');
    }

    private function editUrl(bool $isPage, array $payload): string
    {
        if ($this->adminUrl === '') {
            return '';
        }
        $lang = (string) ($payload['lang'] ?? '');
        $qs   = $lang !== '' ? '?lang=' . rawurlencode($lang) : '';
        if ($isPage) {
            $path = (string) ($payload['path'] ?? '/');
            return $this->adminUrl . '/pages/' . ($path === '/' ? '~' : ltrim($path, '/')) . '/edit' . $qs;
        }
        return $this->adminUrl . '/collections/' . rawurlencode((string) ($payload['collection'] ?? ''))
            . '/' . rawurlencode((string) ($payload['slug'] ?? '')) . '/edit' . $qs;
    }

    private function t(string $key): string
    {
        return (string) ($this->lang[$key] ?? $key);
    }
}
