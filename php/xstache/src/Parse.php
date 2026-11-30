<?php

/**
 * @phan-file-suppress PhanPluginDuplicateAdjacentStatement
 */

declare(strict_types=1);

namespace Xstache;

class Parse
{
    public const EOF = 'EOF';

    public static function parse(string $source)
    {
        $reader = new SourceReader($source);
        $children = self::children($reader);
        if (!$reader->eof()) {
            $message = sprintf("Unparsed input (stopped at '%s')", $reader->peek() ?? self::EOF);
            throw new ParseException($message, $reader->location());
        }

        return new Ast\NodeList($children);
    }

    public static function children(SourceReader $reader): Ast\Child|array|null
    {
        $children = null;

        while (true) {
            $child = self::child($reader);
            if ($child === null) {
                break;
            }

            if (!$children) {
                $children = $child;
            } elseif (is_array($children)) {
                $children[] = $child;
            } else {
                $children = [$children, $child];
            }
        }

        return $children;
    }

    public static function child(SourceReader $reader): ?Ast\Child
    {
        $text = self::text($reader);
        if ($text) {
            return $text;
        }

        $element = self::element($reader);
        if ($element) {
            return $element;
        }

        $section = self::section($reader);
        if ($section) {
            return $section;
        }

        $variable = self::variable($reader);
        if ($variable) {
            return $variable;
        }

        return null;
    }

    public static function element(SourceReader $reader): ?Ast\ElementNode
    {
        $opening = self::openingElement($reader);
        if (!$opening) {
            return null;
        }

        if ($opening->self_closing) {
            return new Ast\ElementNode(
                $opening,
                null,
                null,
            );
        }

        $children = self::children($reader);

        $closing = self::closingElement($reader);
        if (!$closing) {
            throw new ParseException('Expected closing element tag', $reader->location());
        }

        return new Ast\ElementNode(
            $opening,
            $closing,
            $children,
        );
    }

    private static function openingElement(SourceReader $reader): ?Ast\ElementOpeningNode
    {
        $peek = $reader->peek(2);
        if (!$peek || $peek[0] !== '<' || $peek === '</') {
            return null;
        }
        $reader->read(); // Consume the '<'.

        $name = self::identifier($reader);
        if (!$name) {
            $message = sprintf(
                "Expected identifier, got '%s'",
                $reader->peek() ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        $attributes = [];
        while (true) {
            $separator = self::whitespace($reader);
            // There must be some sort of whitespace (newline, space, tab, etc.) after the element
            // name/preceding attribute.
            if ($separator === '') {
                break;
            }

            $attribute = self::attribute($reader);
            if (!$attribute) {
                break;
            }
            $attributes[] = $attribute;
        }

        $self_closing = false;
        if ($reader->peek() === '/') {
            $self_closing = true;
            $reader->read();
        }

        $location = $reader->location();
        $char = $reader->read();
        if ($char !== '>') {
            $message = sprintf(
                "Expected '>', got '%s'",
                $char ?? self::EOF,
            );
            throw new ParseException($message, $location);
        }

        return new Ast\ElementOpeningNode(
            $name,
            $attributes,
            $self_closing,
        );
    }

    private static function closingElement(SourceReader $reader): ?Ast\ElementClosingNode
    {
        if ($reader->peek(2) !== '</') {
            return null;
        }
        $reader->read(); // Consume the '<',
        $reader->read(); // and the '/'.

        $name = self::identifier($reader);
        if (!$name) {
            $message = sprintf(
                "Expected identifier, got '%s'",
                $reader->peek() ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        self::whitespace($reader);
        $location = $reader->location();
        $char = $reader->read();
        if ($char !== '>') {
            $message = sprintf(
                "Expected '>', got '%s'",
                $char ?? self::EOF,
            );
            throw new ParseException($message, $location);
        }

        return new Ast\ElementClosingNode($name);
    }

    public static function attribute(SourceReader $reader): ?Ast\AttributeNode
    {
        $name = self::identifier($reader);
        if (!$name) {
            return null;
        }

        $value = null;
        if ($reader->peek() === '=') {
            $reader->read();
            $variable = self::variable($reader);
            if ($variable) {
                $value = $variable;
            } else {
                $message = sprintf(
                    "Expected variable, got '%s'",
                    $reader->peek() ?? self::EOF,
                );
                throw new ParseException($message, $reader->location());
            }
        }

        return new Ast\AttributeNode($name, $value);
    }

    public static function text(SourceReader $reader): ?Ast\TextNode
    {
        $contains_text = false;

        $value = $reader->readWhile(function (string $char) use (&$contains_text): bool {
            if (self::isWhitespace($char)) {
                return true;
            } elseif ($char === '<' || $char === '{') {
                return false;
            }

            $contains_text = true;

            return true;
        });

        return ($value && $contains_text) ? new Ast\TextNode($value) : null;
    }

    public static function section(SourceReader $reader): Ast\SectionNode|Ast\InvertedSectionNode|null
    {
        $inverted = false;

        $opening = self::openingSection($reader, $inverted);
        if (!$opening) {
            return null;
        }

        $children = self::children($reader);

        $closing = self::closingSection($reader);
        if (!$closing) {
            throw new ParseException('Expected closing section tag', $reader->location());
        }

        return $inverted
            ? new Ast\InvertedSectionNode(
                $opening,
                $closing,
                $children,
            )
            : new Ast\SectionNode(
                $opening,
                $closing,
                $children,
            );
    }

    private static function openingSection(SourceReader $reader, bool &$inverted): ?Ast\SectionOpeningNode
    {
        $peek = $reader->peek(2);
        if ($peek !== '{#' && $peek !== '{^') {
            return null;
        }
        $reader->read(); // Consume the '{'
        $char = $reader->read(); // and the '#' or '^'.
        if ($char === '^') {
            $inverted = true;
        }

        self::whitespace($reader);
        $key = self::key($reader);

        $char = $reader->read();
        if ($char !== '}') {
            $message = sprintf(
                "Expected '}', got '%s'",
                $char ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        return new Ast\SectionOpeningNode($key);
    }

    private static function closingSection(SourceReader $reader): ?Ast\SectionClosingNode
    {
        $peek = $reader->peek(2);
        if ($peek !== '{/') {
            return null;
        }
        $reader->read(); // Consume the '{'
        $reader->read(); // and the '#'.

        self::whitespace($reader);
        $key = self::key($reader);

        $char = $reader->read();
        if ($char !== '}') {
            $message = sprintf(
                "Expected '}', got '%s'",
                $char ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        return new Ast\SectionClosingNode($key);
    }

    public static function variable(SourceReader $reader): ?Ast\VariableNode
    {
        $peek = $reader->peek(2);
        if (
            !$peek
            || $peek[0] !== '{'
            || $peek === '{#'
            || $peek === '{^'
            || $peek === '{/'
        ) {
            return null;
        }
        $reader->read(); // Consume the '{'.

        self::whitespace($reader);
        $key = self::key($reader);

        $char = $reader->read();
        if ($char !== '}') {
            $message = sprintf(
                "Expected '}', got '%s'",
                $char ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        return new Ast\VariableNode($key);
    }

    public static function key(SourceReader $reader): array
    {
        $one = function (SourceReader $reader): ?Ast\KeyNode {
            $value = $reader->readWhile(fn($char) => (
                !self::isWhitespace($char)
                && $char !== '.'
                && $char !== '}'
            ));
            if ($value === '') {
                return null;
            }

            return new Ast\KeyNode($value);
        };

        $head = $one($reader);
        if (!$head) {
            $message = sprintf(
                "Unexpected character '%s' while parsing key",
                $reader->peek() ?? self::EOF,
            );
            throw new ParseException($message, $reader->location());
        }

        $parts = [$head];
        while (true) {
            self::whitespace($reader);
            if ($reader->peek() === '.') {
                $reader->read();
                self::whitespace($reader);
                $next = $one($reader);
                if (!$next) {
                    $message = sprintf(
                        "Unexpected character '%s' while parsing key",
                        $reader->peek() ?? self::EOF,
                    );
                    throw new ParseException($message, $reader->location());
                }
                $parts[] = $next;
            } else {
                break;
            }
        }

        return $parts;
    }

    public static function isIdentifier(string $char): bool
    {
        return
            $char === '-'
            || ($char >= 'a' && $char <= 'z')
            || ($char >= 'A' && $char <= 'Z');
    }

    public static function identifier(SourceReader $reader): ?Ast\IdentifierNode
    {
        $value = $reader->readWhile([self::class, 'isIdentifier']);

        return $value ? new Ast\IdentifierNode($value) : null;
    }

    public static function isWhitespace(string $char): bool
    {
        return match ($char) {
            ' ', "\t", "\n", "\r" => true,
            default => false,
        };
    }

    public static function whitespace(SourceReader $reader): string
    {
        return $reader->readWhile([self::class, 'isWhitespace']);
    }
}
