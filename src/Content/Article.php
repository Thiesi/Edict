<?php

declare(strict_types=1);

namespace Edict\Content;

final readonly class Article
{
    /**
     * @param list<array{slug: string, name: string}> $tags
     */
    public function __construct(
        public int $id,
        public string $kind,
        public string $slug,
        public string $lang,
        public string $title,
        public string $teaser,
        public string $bodyJson,
        public string $status,
        public ?int $publishedAt,
        public int $updatedAt,
        public ?int $deletedAt,
        public array $tags,
        public ?string $draftJson,
        public int $draftVersion,
        public ?int $coverMediaId = null,
        public string $coverAlt = '',
        public ?int $revisedAt = null,
        // Published, with a publish time still ahead when this was loaded. Readers see
        // it from then on, with nothing else having to happen.
        public bool $scheduled = false,
        // From the published body's words, stored when it was published (migration 0018).
        public int $readingMinutes = 1,
        // Null: the admin's own.
        public ?Author $author = null,
        // The same piece in the other language, whether or not readers can see it.
        public ?int $translationId = null,
    ) {}

    /**
     * "6 min read", in the article's own language, like the rest of its meta line.
     */
    public function readingTime(): string
    {
        return $this->lang === 'de' ? $this->readingMinutes . ' Min. Lesezeit' : $this->readingMinutes . ' min read';
    }

    /**
     * Whether the text has a code block, which needs the script that colours it.
     */
    public function hasCode(): bool
    {
        return str_contains($this->bodyJson, '"codeBlock"');
    }

    /**
     * What the editor shows: the draft, or the live version if nothing differs.
     */
    public function input(): ArticleInput
    {
        return $this->draftJson !== null ? ArticleInput::fromJson($this->draftJson) : $this->liveInput();
    }

    /**
     * What readers see now, as the editor's fields.
     */
    public function liveInput(): ArticleInput
    {
        return new ArticleInput(
            $this->title,
            $this->slug,
            $this->lang,
            $this->teaser,
            $this->bodyJson,
            implode(', ', array_column($this->tags, 'name')),
            $this->coverMediaId,
            $this->coverAlt,
        );
    }

    /**
     * The title in admin lists. A brand-new draft has none yet.
     */
    public function workingTitle(): string
    {
        $title = $this->input()->title;

        return $title === '' ? 'Untitled' : $title;
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /**
     * Published and its time has come: readers see it.
     */
    public function isLive(): bool
    {
        return $this->isPublished() && !$this->scheduled;
    }

    /**
     * Only a piece readers have never seen can be scheduled. A published date is kept
     * from the first publish, so moving it later would change a date readers saw.
     */
    public function canBeScheduled(): bool
    {
        return $this->deletedAt === null && ($this->publishedAt === null || $this->scheduled);
    }

    /**
     * Whether publishing would change anything. A draft alone doesn't mean that: typing a
     * word and taking it back leaves one too.
     */
    public function hasPendingChanges(): bool
    {
        return $this->isPublished() && $this->draftJson !== null && !$this->input()->changesNothingIn($this->liveInput());
    }

    /**
     * What to store when this is saved: nothing if it is just what is published already.
     */
    public function draftFor(ArticleInput $input): ?string
    {
        return $this->isPublished() && $input->changesNothingIn($this->liveInput()) ? null : $input->toJson();
    }

    /**
     * This article as its draft would look, for the preview.
     *
     * @param int|null $readingMinutes the draft's reading time, if known (Articles::readingMinutes)
     */
    public function asDraft(?int $readingMinutes = null): self
    {
        $input = $this->input();

        return new self(
            $this->id,
            $this->kind,
            $this->slug,
            in_array($input->lang, ['de', 'en'], true) ? $input->lang : $this->lang,
            $input->title === '' ? 'Untitled' : $input->title,
            $input->teaser,
            $input->body,
            $this->status,
            $this->publishedAt,
            $this->updatedAt,
            $this->deletedAt,
            $input->tagList(),
            $this->draftJson,
            $this->draftVersion,
            $input->cover,
            $input->coverAlt,
            $this->revisedAt,
            $this->scheduled,
            $readingMinutes ?? $this->readingMinutes,
            $this->author,
            $this->translationId,
        );
    }
}
