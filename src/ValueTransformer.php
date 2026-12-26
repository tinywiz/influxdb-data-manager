<?php
declare(strict_types=1);

final class ValueTransformer
{
    public const OPERATIONS = ['set', 'multiply', 'divide', 'add', 'subtract', 'convert'];
    public const TYPES = ['float', 'int', 'uint', 'bool', 'string'];

    /**
     * @return array{value:mixed,type:string}
     * @throws InvalidArgumentException with a user-facing explanation
     */
    public static function apply(mixed $value, string $type, string $operation, mixed $operand = null, ?string $targetType = null): array
    {
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new InvalidArgumentException(t('Okänd åtgärd.'));
        }
        if ($targetType !== null && $targetType !== '') {
            if (!in_array($targetType, self::TYPES, true)) {
                throw new InvalidArgumentException(t('Okänd datatyp.'));
            }
        } else {
            $targetType = null;
        }
        if (!in_array($type, self::TYPES, true)) {
            $type = 'string';
        }

        if ($operation === 'set') {
            if ($targetType === null) {
                throw new InvalidArgumentException(t('Välj datatyp för det nya värdet.'));
            }
            return ['value' => coerce_typed_value($operand, $targetType), 'type' => $targetType];
        }

        if ($operation === 'convert') {
            if ($targetType === null) {
                throw new InvalidArgumentException(t('Välj vilken datatyp värdet ska konverteras till.'));
            }
            return ['value' => coerce_typed_value($value, $targetType), 'type' => $targetType];
        }

        if (!in_array($type, ['float', 'int', 'uint'], true)) {
            throw new InvalidArgumentException(t('Numeriska operationer kan bara användas på float-, integer- eller unsigned integer-värden.'));
        }
        if (is_bool($operand) || $operand === null || !is_numeric($operand) || !is_finite((float)$operand)) {
            throw new InvalidArgumentException(t('Ange ett giltigt numeriskt värde för åtgärden.'));
        }
        if ($operation === 'divide' && (float)$operand == 0.0) {
            throw new InvalidArgumentException(t('Det går inte att dividera med noll.'));
        }
        $targetType ??= $type;
        if (!in_array($targetType, self::TYPES, true)) {
            throw new InvalidArgumentException(t('Ogiltig måltyp.'));
        }

        $numeric = (float)$value;
        $op = (float)$operand;
        $result = match ($operation) {
            'multiply' => $numeric * $op,
            'divide' => $numeric / $op,
            'add' => $numeric + $op,
            'subtract' => $numeric - $op,
        };
        if (!is_finite($result)) {
            throw new InvalidArgumentException(t('Beräkningen gav ett oändligt eller ogiltigt värde.'));
        }
        if ($targetType === 'float') {
            return ['value' => $result, 'type' => 'float'];
        }
        if ($targetType === 'string') {
            return ['value' => (string)$result, 'type' => 'string'];
        }
        if ($targetType === 'bool') {
            throw new InvalidArgumentException(t('En numerisk operation kan inte ge en boolean utan en explicit konvertering.'));
        }
        // int / uint: require a whole number and enforce the 64-bit type range.
        if (abs($result - round($result)) > 1e-9) {
            throw new InvalidArgumentException(t('Resultatet {result} är inte ett heltal. Välj datatypen Float för att tillåta decimaler.', ['result' => $result]));
        }
        $rounded = round($result);
        if ($targetType === 'uint' && $rounded < 0) {
            throw new InvalidArgumentException(t('Ett unsigned integer-värde kan inte vara negativt.'));
        }
        if ($targetType === 'int' && ($rounded > 9223372036854775807 || $rounded < -9223372036854775808)) {
            throw new InvalidArgumentException(t('Resultatet ligger utanför 64-bitarsomfånget för Integer.'));
        }
        if ($targetType === 'uint' && $rounded > 18446744073709551615) {
            throw new InvalidArgumentException(t('Resultatet ligger utanför 64-bitarsomfånget för Unsigned integer.'));
        }
        if (is_float($rounded) && $rounded >= 9223372036854775808) {
            return ['value' => sprintf('%.0f', $rounded), 'type' => 'uint'];
        }
        return ['value' => (int)$rounded, 'type' => $targetType];
    }
}
