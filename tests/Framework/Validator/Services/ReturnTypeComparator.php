<?php

namespace StubTests\Framework\Validator\Services;

use StubTests\Framework\Model\PHPClass;
use StubTests\Framework\Model\PHPClassLikeObject;
use StubTests\Framework\Model\PHPInterface;

/**
 * Decides whether a stub return type is equivalent to the reflected one.
 *
 * Extracted because the method and function variants of the return-type check had drifted:
 * ClassMethodsReturnTypesCheck carried two deliberate allowances that
 * Functions/FunctionReturnTypesCheck did not, and AbstractCallableCheck::findCallable()
 * resolves "Class::method" ids — so the function variant *can* be handed a method, and would
 * then report a mismatch its sibling accepts. Sharing the decision makes that drift
 * impossible rather than merely unlikely.
 *
 * Only the equivalence decision lives here. The two checks word their messages and their
 * success notes differently, and that is left to them.
 */
final class ReturnTypeComparator
{
    /**
     * Are the two already-normalised types equivalent, allowing for the documented cases?
     *
     * @param string|null $normalizedRefl Normalised reflection type
     * @param string|null $normalizedStub Normalised stub type
     * @param list<string> $staticTargets Class names a stub `static` may stand for (see
     *        lateStaticBindingTargets()); empty for a global function, where `static` means nothing.
     *        Required, so a caller cannot silently fall back to accepting any class.
     */
    public static function areEquivalent(?string $normalizedRefl, ?string $normalizedStub, array $staticTargets): bool
    {
        if ($normalizedRefl === $normalizedStub) {
            return true;
        }

        if (self::stubStaticMatchesReflectionClassName($normalizedRefl, $normalizedStub, $staticTargets)) {
            return true;
        }

        return self::stubNarrowsBool($normalizedRefl, $normalizedStub);
    }

    /**
     * The class names a stub `static` may stand for on a method of $reflectionEntity: the entity
     * itself, its parent classes and every interface it implements (or, for an interface, extends).
     *
     * Taken from reflection, the source of truth: reflection names the class that declares the
     * method, which for an inherited method is an ancestor (SimpleXMLIterator::children() reports
     * SimpleXMLElement). Names carry no leading backslash, like normalised types.
     *
     * @return list<string>
     */
    public static function lateStaticBindingTargets(PHPClassLikeObject $reflectionEntity): array
    {
        $targets = [ltrim((string)($reflectionEntity->getId() ?? $reflectionEntity->getName()), '\\')];
        if ($reflectionEntity instanceof PHPClass) {
            $targets = array_merge($targets, (new ClassAncestorNamesExtractor())->extract($reflectionEntity));
        }
        $interfaces = $reflectionEntity instanceof PHPInterface
            ? $reflectionEntity->getParentInterfaces()
            : $reflectionEntity->getImplementedInterfaces();
        foreach ($interfaces as $interface) {
            $targets[] = ltrim((string)($interface->getId() ?? $interface->getName()), '\\');
        }

        return array_values(array_unique(array_filter($targets, fn (string $name): bool => $name !== '')));
    }

    /**
     * A stub may declare the covariant `static` where reflection names a concrete class.
     *
     * Each `static` component in the stub must correspond to either a `static` component or a
     * class-name component in reflection that is one of $staticTargets (the class or one of its
     * ancestors); the remaining union parts must then match exactly. Any other class is a real
     * mismatch: stub `static` on DateTime::getTimezone() where reflection has DateTimeZone.
     *
     * This covers direct declarations (stub `static` vs reflection `DateTime`), inherited methods
     * (stub `static|null` from SimpleXMLElement vs reflection `SimpleXMLElement|null` reported for
     * SimpleXMLIterator), and reflection `static` itself.
     *
     * A reflection `static` is consumed like any other component, never short-circuited: the
     * rest of the union must still match, so stub `static|null` vs reflection `static` (a
     * dropped or added `?`) is a mismatch.
     *
     * A global function has no late static binding: its callers pass no targets, so a stub
     * `static` there never matches a class name.
     *
     * @param list<string> $staticTargets
     */
    private static function stubStaticMatchesReflectionClassName(?string $normalizedRefl, ?string $normalizedStub, array $staticTargets): bool
    {
        if ($normalizedStub === null || $normalizedRefl === null) {
            return false;
        }

        $stubParts = explode('|', $normalizedStub);
        if (!in_array('static', $stubParts, true)) {
            return false;
        }

        $reflParts = explode('|', $normalizedRefl);

        foreach ($stubParts as $stubKey => $part) {
            if ($part !== 'static') {
                continue;
            }
            // Prefer an exact `static` on the reflection side; otherwise consume a class name.
            $reflKey = array_search('static', $reflParts, true);
            if ($reflKey === false) {
                foreach ($reflParts as $candidateKey => $reflPart) {
                    if (in_array(ltrim($reflPart, '\\'), $staticTargets, true)) {
                        $reflKey = $candidateKey;
                        break;
                    }
                }
            }
            if ($reflKey === false) {
                return false;
            }
            unset($reflParts[$reflKey], $stubParts[$stubKey]);
        }

        sort($stubParts);
        sort($reflParts);

        return array_values($stubParts) === array_values($reflParts);
    }

    /**
     * A stub may narrow `bool` to `true` or `false` (the TentativeType pattern); reflection
     * always reports the wider `bool`. The stub is intentionally more specific.
     */
    private static function stubNarrowsBool(?string $normalizedRefl, ?string $normalizedStub): bool
    {
        return $normalizedRefl === 'bool' && ($normalizedStub === 'true' || $normalizedStub === 'false');
    }
}
