<?php
declare(strict_types=1);

/**
 * Parse only the literal return-array format emitted by the browser installer.
 * This deliberately never includes or evaluates config.php.
 *
 * @return array<string,mixed>
 */
function cms_installation_diagnostic_parse_config(string $source): array
{
    try {
        $tokens = token_get_all($source, TOKEN_PARSE);
    } catch (ParseError $exception) {
        throw new RuntimeException('Config PHP syntax is invalid.', 0, $exception);
    }

    $tokens = array_values(array_filter(
        $tokens,
        static fn (mixed $token): bool => !is_array($token)
            || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)
    ));
    $index = 0;
    while (isset($tokens[$index])
        && !(is_array($tokens[$index]) && $tokens[$index][0] === T_RETURN)) {
        $index++;
    }
    if (!isset($tokens[$index])) {
        throw new RuntimeException('Config does not contain a return statement.');
    }
    $prefix = array_slice($tokens, 0, $index);
    $validPrefix = count($prefix) === 7
        && is_array($prefix[0]) && $prefix[0][0] === T_DECLARE
        && $prefix[1] === '('
        && is_array($prefix[2]) && $prefix[2][0] === T_STRING && $prefix[2][1] === 'strict_types'
        && $prefix[3] === '='
        && is_array($prefix[4]) && $prefix[4][0] === T_LNUMBER && (int) $prefix[4][1] === 1
        && $prefix[5] === ')'
        && $prefix[6] === ';';
    if (!$validPrefix) {
        throw new RuntimeException('Config contains unsupported statements before its return array.');
    }
    $index++;

    $next = static function () use (&$tokens, &$index): mixed {
        return $tokens[$index] ?? null;
    };
    $consume = static function (string $expected) use (&$tokens, &$index): void {
        $actual = $tokens[$index] ?? null;
        if ($actual !== $expected) {
            throw new RuntimeException('Config contains an unsupported expression.');
        }
        $index++;
    };

    $parseValue = null;
    $parseValue = static function () use (&$parseValue, &$tokens, &$index, $next, $consume): mixed {
        $token = $next();
        if (is_array($token) && $token[0] === T_ARRAY) {
            $index++;
            $consume('(');
            $result = [];
            while (($nextToken = $next()) !== ')') {
                if ($nextToken === null) {
                    throw new RuntimeException('Config array is incomplete.');
                }
                $first = $parseValue();
                $arrow = $next();
                if (is_array($arrow) && $arrow[0] === T_DOUBLE_ARROW) {
                    $index++;
                    $value = $parseValue();
                    if (!is_string($first) && !is_int($first)) {
                        throw new RuntimeException('Config array key has an unsupported type.');
                    }
                    $result[$first] = $value;
                } else {
                    $result[] = $first;
                }
                if ($next() === ',') {
                    $index++;
                    continue;
                }
                if ($next() !== ')') {
                    throw new RuntimeException('Config array separator is invalid.');
                }
            }
            $consume(')');
            return $result;
        }

        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $index++;
            $literal = $token[1];
            if ($literal[0] === "'") {
                return str_replace(
                    ["\\\\", "\\'"],
                    ["\\", "'"],
                    substr($literal, 1, -1)
                );
            }
            return stripcslashes(substr($literal, 1, -1));
        }

        if (is_array($token) && $token[0] === T_LNUMBER) {
            $index++;
            return (int) $token[1];
        }
        if (is_array($token) && $token[0] === T_DNUMBER) {
            $index++;
            return (float) $token[1];
        }
        if (is_array($token) && $token[0] === T_STRING) {
            $index++;
            return match (strtolower($token[1])) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => throw new RuntimeException('Config contains a non-literal value.'),
            };
        }

        throw new RuntimeException('Config contains an unsupported value.');
    };

    $config = $parseValue();
    if (!is_array($config)) {
        throw new RuntimeException('Config return value is not an array.');
    }
    if ($next() === ';') {
        $index++;
    }
    if ($index !== count($tokens)) {
        throw new RuntimeException('Config contains trailing executable statements.');
    }
    return $config;
}
