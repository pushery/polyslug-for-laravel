<?php

declare(strict_types=1);

namespace Polyslug\Exceptions;

use Polyslug\Support\PolyslugHead;
use RuntimeException;

/**
 * Thrown when a #[Polyslug] attribute (or a PolyslugConfig from a polyslug() override)
 * combines mutually exclusive options.
 *
 * Two shapes of mistake end up here. One is a pair that contradicts itself — `idLess: true`
 * with `unique: false`, where the URL is the slug alone and so the slug must stay unique to
 * resolve; or `slugless: true` with `idLess: true`, which drops both halves of the URL. The
 * other is an option that would do nothing without saying so, which is refused for the reason the
 * reclaim messages give: whoever set it believes a behavior changed, and the only way they
 * would find out otherwise is from the behavior they were trying to change.
 */
final class MisconfiguredPolyslug extends RuntimeException
{
    public static function reclaimRequiresIdLess(): self
    {
        return new self(
            'A #[Polyslug] model cannot set `reclaim: true` without `idLess: true`: on a model whose '
            .'URL carries an encoded id, a retired slug is already free to reuse, so reclaim would '
            .'change nothing. Add `idLess: true` if the URL is the slug alone, or drop `reclaim`.'
        );
    }

    public static function reclaimActiveRequiresReclaim(): self
    {
        return new self(
            'A #[Polyslug] model cannot set `reclaimActive: true` without `reclaim: true`: '
            .'reclaimActive widens reclaim from retired names to a name another record still '
            .'holds, so on its own it would take the name from a live holder and then be refused '
            .'by that holder\'s own retired rows. Add `reclaim: true`, or drop `reclaimActive`.'
        );
    }

    public static function sluglessExcludesIdLess(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `slugless: true` with `idLess: true`: slugless drops '
            .'the slug and keeps the encoded id, idLess drops the encoded id and keeps the slug, so '
            .'together they leave nothing for the URL to carry. Pick the half the URL should be.'
        );
    }

    public static function sluglessExcludesMaxLength(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `slugless: true` with `maxLength`: maxLength trims '
            .'the SLUG, and a slugless model has none — the length of its URL is the length of the '
            .'encoder token. Set `polyslug.random_token.length`, or '
            .'`encoderOptions: [\'length\' => …]` for this model alone, and drop `maxLength`.'
        );
    }

    public static function sluglessExcludesReserved(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `slugless: true` with `reserved`: reserved words keep '
            .'a generated SLUG from taking a name, and a slugless model generates none. Drop '
            .'`reserved`, or drop `slugless: true` if the URL should carry a name after all.'
        );
    }

    public static function sluglessTakesNoSource(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `slugless: true` with `source`: the source columns '
            .'exist to build a slug, and a slugless URL carries none — leaving them would read as if '
            .'renaming the record still changed its URL. Drop `source`.'
        );
    }

    public static function sourceIsRequired(): self
    {
        return new self(
            'A #[Polyslug] model must declare `source` — the column(s) its slug is built from. The '
            .'only exception is `slugless: true`, whose URL is the encoder token alone and has no '
            .'slug to build.'
        );
    }

    public static function identityExcludesEncoder(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `identity` with `encoder` or `encoderOptions`: the '
            .'identity column is the token of its URL, so no encoder is ever asked for one, and an '
            .'encoder named beside it would read as if it still shaped the URL. Drop `encoder` and '
            .'`encoderOptions`, or drop `identity` to have the encoder build the token from the key.'
        );
    }

    public static function identityExcludesIdLess(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `identity` with `idLess: true`: the identity column '
            .'supplies the token of the URL, and idLess drops the token, so the column would never '
            .'be read. Drop `idLess` to route on the column, or drop `identity` for a URL that is the '
            .'slug alone.'
        );
    }

    public static function identityOfRequiresIdentity(): self
    {
        return new self(
            'A #[Polyslug] model cannot set `identityOf` without `identity`: the column a token was '
            .'taken from is read only for an address whose token the identity column no longer holds, '
            .'so without an identity column it would never be read. Add `identity` naming the column '
            .'that holds the token, or drop `identityOf`.'
        );
    }

    public static function identitySecondRequiresIdentityOf(): self
    {
        return new self(
            'A #[Polyslug] model cannot set `identitySecond` without `identityOf`: a second id tells '
            .'apart two records that carry the same id in the column `identityOf` names, so without '
            .'that column there is no id for it to tell apart. Add `identityOf` naming the column the '
            .'token was taken from, or drop `identitySecond`.'
        );
    }

    public static function computedSlugMustNotBeUnique(): self
    {
        return new self(
            'A #[Polyslug] model with `stored: false` must also set `unique: false`: a computed slug '
            .'is built from its source on every call and written nowhere, so nothing can keep two '
            .'records from computing the same one, and the token after it tells them apart. Add '
            .'`unique: false`, or drop `stored: false` to store slugs that are kept unique.'
        );
    }

    public static function computedSlugExcludesIdLess(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `stored: false` with `idLess: true`: an idLess URL is '
            .'resolved by looking its slug up, and a computed slug is stored nowhere to look up. Drop '
            .'`idLess` so the URL carries a token, or drop `stored: false`.'
        );
    }

    public static function computedSlugExcludesImmutable(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `stored: false` with `immutable: true`: an immutable '
            .'slug keeps the value it was first written with, and a computed slug is never written, '
            .'so it follows its source on every call. Drop `immutable`, or drop `stored: false` to '
            .'keep the first slug.'
        );
    }

    public static function computedSlugIsNotWritten(string $model): self
    {
        return new self(
            $model.' computes its slug with `stored: false`, so setSlug() and seedSlug() have '
            .'nothing to write: the slug follows the source on every call and no row holds it. '
            .'Change the source instead, or drop `stored: false` to store slugs.'
        );
    }

    public static function preserveCaseExcludesNativeUnicode(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `preserveCase: true` with `unicode: \'native\'`: uniqueness is '
            .'enforced by a case-insensitive index, and `lower()` does not agree across engines on non-ASCII '
            .'letters — PostgreSQL folds them, SQLite does not. An unfolded native slug would therefore collide '
            .'on one engine and not on another. `unicode: \'ascii\'` transliterates first, so every stored slug '
            .'is ASCII and every engine folds it the same way.'
        );
    }

    /**
     * @param  list<string>  $directives
     */
    public static function robotsDirectiveMustPreventIndexing(string $model, array $directives): self
    {
        $given = $directives === [] ? 'nothing' : '`'.implode(', ', $directives).'`';

        return new self(
            $model.'::polyslugRobotsDirective() returned '.$given.', which does not keep the page out '
            .'of the index. This method is only consulted for a locale polyslugIsRoutable() already '
            .'refused, so the directive must contain `noindex` or `none` — anything else contradicts '
            .'the gate that hides the page. An empty answer is refused for a sharper reason: it renders '
            .'NO robots tag at all, and a page without one is indexable by default. Use '
            .'`[\'noindex\', \'follow\']` to keep the page out of the index while its links still '
            .'count, or drop the override to keep the historical `none`.'
        );
    }

    /**
     * @param  list<string>  $unknown
     */
    public static function robotsDirectiveIsNotVocabulary(string $model, array $unknown): self
    {
        return new self(
            $model.'::polyslugRobotsDirective() returned `'.implode(', ', $unknown).'`, which is not a '
            .'robots directive any crawler defines. An unrecognized token is silently ignored, so a '
            .'typo in a directive meant to restrict a page does nothing and looks like it worked — '
            .'`nofollw` for `nofollow` renders a tag a reader would swear is correct. Use one of: '
            .implode(', ', PolyslugHead::robotsVocabulary()).'.'
        );
    }

    public static function maxLengthMustBePositive(int $maxLength): self
    {
        return new self(
            'A #[Polyslug] model cannot set `maxLength` to ['.$maxLength.']: '
            .'a limit below 1 is no length a slug can have, and it used to shorten every slug '
            .'without a word: 0 left each one empty, so every URL fell back to the encoded id alone, and a '
            .'negative limit cut that many characters off the end of each. '
            .'Set a length of at least 1, or drop `maxLength` to keep the length of the column.'
        );
    }

    public static function separatorIsNotUrlSafe(string $separator): self
    {
        return new self(
            'A #[Polyslug] model cannot use the separator ['.$separator.']: '
            .'a slug sits in the path segment before its token, so the separator may only use `-`, `.` and `~`. '
            .'`_` separates the slug from the token and `/` separates the slugs of a nested URL, so a slug '
            .'of two words with either is split at it and never found at its own address. '
            .'Pick `-`, `.` or `~`.'
        );
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownOption(string $option, string $value, array $allowed): self
    {
        return new self(
            'A #[Polyslug] model cannot set `'.$option.'` to ['.$value.']: '
            .'the option takes one of ['.implode(', ', $allowed).'], and any other value used to '
            .'fall back to the default without a word. '
            .'Use one of those values.'
        );
    }

    /**
     * @param  mixed  $value  the value the configuration holds, which a host may write as any type
     * @param  list<string>  $allowed
     */
    public static function unknownConfigValue(string $key, mixed $value, array $allowed): self
    {
        return new self(
            'The setting `polyslug.'.$key.'` cannot be ['.(is_scalar($value) ? (string) $value : get_debug_type($value)).']: '
            .'it takes one of ['.implode(', ', $allowed).'], and any other value used to '
            .'fall back to the default without a word. '
            .'Set one of those values in config/polyslug.php, or remove the key for the default.'
        );
    }

    public static function idLessRequiresUnique(): self
    {
        return new self(
            'A #[Polyslug] model cannot combine `idLess: true` with `unique: false`: an idLess URL is '
            .'the slug alone, so the slug must stay unique to resolve. Drop `unique: false`, or drop '
            .'`idLess: true` so the encoded id can disambiguate records that share a slug.'
        );
    }
}
