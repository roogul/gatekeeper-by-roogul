<?php

namespace roogul\gatekeeper\models;

use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\Site;
use DateTime;

class Link extends Model
{
    public const SCOPE_SITE = 'site';
    public const SCOPE_ENTRY = 'entry';

    public ?int $id = null;
    public ?string $uid = null;
    public string $label = '';
    public string $scope = self::SCOPE_SITE;
    public ?int $siteId = null;
    public ?int $elementId = null;
    public ?DateTime $expiryDate = null;
    public ?int $maxUses = null;
    public int $uses = 0;
    public ?DateTime $lastUsedAt = null;
    public ?DateTime $revokedAt = null;
    public ?int $createdById = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;

    private ElementInterface|false|null $_element = null;

    protected function defineRules(): array
    {
        return [
            [['label', 'scope'], 'required'],
            [['label'], 'string', 'max' => 255],
            [['scope'], 'in', 'range' => [self::SCOPE_SITE, self::SCOPE_ENTRY]],
            [['siteId', 'elementId', 'maxUses'], 'integer'],
            [['maxUses'], 'integer', 'min' => 1],
            [['elementId', 'siteId'], 'required', 'when' => fn() => $this->scope === self::SCOPE_ENTRY],
            [['elementId'], 'validateElement'],
            [['expiryDate'], 'validateExpiry'],
        ];
    }

    public function validateElement(): void
    {
        if ($this->scope !== self::SCOPE_ENTRY || !$this->elementId) {
            return;
        }

        $entry = $this->getElement();
        if (!$entry) {
            $this->addError('elementId', 'Choose an entry.');
        } elseif ($entry->getStatus() !== Entry::STATUS_LIVE) {
            $this->addError('elementId', 'Only live entries can be shared.');
        } elseif (!$entry->getUrl()) {
            $this->addError('elementId', 'That entry has no URL on this site.');
        }
    }

    public function validateExpiry(): void
    {
        if ($this->expiryDate && $this->expiryDate <= new DateTime()) {
            $this->addError('expiryDate', 'Expiry must be in the future.');
        }
    }

    public function attributeLabels(): array
    {
        return [
            'elementId' => 'Entry',
            'siteId' => 'Site',
            'maxUses' => 'Max uses',
            'expiryDate' => 'Expires',
        ];
    }

    public function getIsRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function getIsExpired(): bool
    {
        return $this->expiryDate !== null && $this->expiryDate <= new DateTime();
    }

    public function getIsUsedUp(): bool
    {
        return $this->maxUses !== null && $this->uses >= $this->maxUses;
    }

    /**
     * Whether someone who already opened the link can keep browsing.
     * Max uses only limits opening the link, not page views after that.
     */
    public function getIsActive(): bool
    {
        return !$this->getIsRevoked() && !$this->getIsExpired();
    }

    /** Whether the link can be opened (redeemed) right now. */
    public function getCanRedeem(): bool
    {
        return $this->getIsActive() && !$this->getIsUsedUp();
    }

    public function getStatus(): string
    {
        return match (true) {
            $this->getIsRevoked() => 'revoked',
            $this->getIsExpired() => 'expired',
            $this->getIsUsedUp() => 'used',
            default => 'active',
        };
    }

    public function getStatusLabel(): string
    {
        return match ($this->getStatus()) {
            'revoked' => 'Revoked',
            'expired' => 'Expired',
            'used' => 'All uses spent',
            default => 'Active',
        };
    }

    /** CP status colour class. */
    public function getStatusColor(): string
    {
        return match ($this->getStatus()) {
            'active' => 'green',
            'used' => 'orange',
            default => 'red',
        };
    }

    public function getElement(): ?Entry
    {
        if ($this->_element === null) {
            $this->_element = $this->elementId
                ? (Entry::find()->id($this->elementId)->siteId($this->siteId)->status(null)->one() ?? false)
                : false;
        }

        return $this->_element ?: null;
    }

    public function getSite(): ?Site
    {
        return $this->siteId ? Craft::$app->getSites()->getSiteById($this->siteId) : null;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdById ? Craft::$app->getUsers()->getUserById($this->createdById) : null;
    }

    public function getScopeLabel(): string
    {
        if ($this->scope === self::SCOPE_ENTRY) {
            return 'Entry: ' . ($this->getElement()?->title ?? 'Deleted entry');
        }

        return $this->getSite() ? 'Site: ' . $this->getSite()->getName() : 'All sites';
    }

    /** Where someone lands after opening the link. */
    public function getDestinationUrl(): ?string
    {
        if ($this->scope === self::SCOPE_ENTRY) {
            return $this->getElement()?->getUrl();
        }

        return $this->getSite()?->getBaseUrl() ?? Craft::$app->getSites()->getCurrentSite()->getBaseUrl();
    }
}
