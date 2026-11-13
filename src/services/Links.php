<?php

namespace roogul\gatekeeper\services;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use roogul\gatekeeper\db\Table;
use roogul\gatekeeper\models\Link;
use roogul\gatekeeper\Plugin;
use roogul\gatekeeper\records\LinkRecord;
use yii\base\Component;

class Links extends Component
{
    /** Only bump lastUsedAt this often while someone browses, to save writes. */
    private const TOUCH_INTERVAL = 300;

    /** @var array<string, Link|false> */
    private array $_byUid = [];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Saves a new link and returns the raw token. The token is only ever
     * available here — the database keeps a hash.
     */
    public function createLink(Link $link): ?string
    {
        if ($link->scope === Link::SCOPE_SITE) {
            $link->elementId = null;
        }

        if (!$link->validate()) {
            return null;
        }

        $token = Craft::$app->getSecurity()->generateRandomString(40);

        $record = new LinkRecord();
        $record->label = $link->label;
        $record->tokenHash = self::hashToken($token);
        $record->scope = $link->scope;
        $record->siteId = $link->siteId;
        $record->elementId = $link->elementId;
        $record->expiryDate = Db::prepareDateForDb($link->expiryDate);
        $record->maxUses = $link->maxUses;
        $record->uses = 0;
        $record->createdById = Craft::$app->getUser()->getId();
        $record->save(false);

        $link->id = $record->id;
        $link->uid = $record->uid;

        return $token;
    }

    public function getUrlForToken(string $token, Link $link): string
    {
        $path = trim(Plugin::getInstance()->getSettings()->accessPath, '/') . '/' . $token;

        return UrlHelper::siteUrl($path, null, null, $link->siteId);
    }

    public function getLinkById(int $id): ?Link
    {
        return $this->createModel($this->baseQuery()->where(['id' => $id])->one());
    }

    public function getLinkByUid(string $uid): ?Link
    {
        if (!array_key_exists($uid, $this->_byUid)) {
            $this->_byUid[$uid] = $this->createModel($this->baseQuery()->where(['uid' => $uid])->one()) ?? false;
        }

        return $this->_byUid[$uid] ?: null;
    }

    public function getLinkByToken(string $token): ?Link
    {
        return $this->createModel($this->baseQuery()->where(['tokenHash' => self::hashToken($token)])->one());
    }

    /** @return Link[] */
    public function getAllLinks(): array
    {
        return array_map(fn($row) => $this->createModel($row), $this->baseQuery()->orderBy(['dateCreated' => SORT_DESC])->all());
    }

    /** @return Link[] */
    public function getLinksForElement(int $elementId, int $siteId): array
    {
        $rows = $this->baseQuery()
            ->where(['elementId' => $elementId, 'siteId' => $siteId, 'revokedAt' => null])
            ->orderBy(['dateCreated' => SORT_DESC])
            ->all();

        return array_values(array_filter(
            array_map(fn($row) => $this->createModel($row), $rows),
            fn(Link $link) => $link->getIsActive(),
        ));
    }

    /**
     * Records that someone opened the link. Returns false if the last use was
     * taken in the meantime (the max-uses check is done in the UPDATE itself).
     */
    public function recordRedemption(Link $link): bool
    {
        $now = Db::prepareDateForDb(new DateTime());
        $request = Craft::$app->getRequest();
        $logIps = Plugin::getInstance()->getSettings()->logIpAddresses;

        $condition = ['and', ['id' => $link->id], ['revokedAt' => null]];
        if ($link->maxUses !== null) {
            $condition[] = ['<', 'uses', $link->maxUses];
        }

        $updated = Db::update(Table::LINKS, [
            'uses' => new \yii\db\Expression('[[uses]] + 1'),
            'lastUsedAt' => $now,
        ], $condition, [], false);

        if (!$updated) {
            return false;
        }

        Db::insert(Table::LINK_USES, [
            'linkId' => $link->id,
            'ipAddress' => $logIps ? $request->getUserIP() : null,
            'userAgent' => $logIps ? mb_substr((string)$request->getUserAgent(), 0, 255) : null,
        ]);

        $link->uses++;
        $link->lastUsedAt = new DateTime();

        return true;
    }

    /** Bumps lastUsedAt while a link holder browses, at most every few minutes. */
    public function touch(Link $link): void
    {
        if ($link->lastUsedAt && (time() - $link->lastUsedAt->getTimestamp()) < self::TOUCH_INTERVAL) {
            return;
        }

        Db::update(Table::LINKS, ['lastUsedAt' => Db::prepareDateForDb(new DateTime())], ['id' => $link->id], [], false);
        $link->lastUsedAt = new DateTime();
    }

    public function revoke(Link $link): void
    {
        Db::update(Table::LINKS, ['revokedAt' => Db::prepareDateForDb(new DateTime())], ['id' => $link->id]);
        $link->revokedAt = new DateTime();
        unset($this->_byUid[$link->uid]);
    }

    public function delete(Link $link): void
    {
        Db::delete(Table::LINKS, ['id' => $link->id]);
        unset($this->_byUid[$link->uid]);
    }

    /** @return array[] Latest redemptions for a link. */
    public function getUses(Link $link, int $limit = 50): array
    {
        return (new Query())
            ->from(Table::LINK_USES)
            ->where(['linkId' => $link->id])
            ->orderBy(['dateCreated' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    private function baseQuery(): Query
    {
        return (new Query())
            ->select([
                'id', 'uid', 'label', 'scope', 'siteId', 'elementId', 'expiryDate', 'maxUses', 'uses',
                'lastUsedAt', 'revokedAt', 'createdById', 'dateCreated', 'dateUpdated',
            ])
            ->from(Table::LINKS);
    }

    private function createModel(?array $row): ?Link
    {
        if (!$row) {
            return null;
        }

        foreach (['expiryDate', 'lastUsedAt', 'revokedAt', 'dateCreated', 'dateUpdated'] as $key) {
            $row[$key] = $row[$key] ? DateTimeHelper::toDateTime($row[$key]) : null;
        }
        foreach (['id', 'siteId', 'elementId', 'maxUses', 'uses', 'createdById'] as $key) {
            $row[$key] = $row[$key] !== null ? (int)$row[$key] : null;
        }
        $row['uses'] ??= 0;

        return new Link($row);
    }
}
