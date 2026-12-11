<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Execution\InputObject;
use PHPUnit\Framework\TestCase;

final class InputObjectTest extends TestCase
{
    public function testFieldsNamedLikeParametersArePassedRelationsAsIds(): void
    {
        $values = [
            'dryRun' => true,
            'product_limit' => 5,
            'Folder' => ['type' => 'object', 'id' => 12],
            'products' => [['type' => 'object', 'id' => 1], ['type' => 'object', 'id' => 2]],
            'languages' => ['de', 'en'],
            'title' => ['de' => 'Titel', 'en' => 'Title'], // localized - cannot be passed
            'empty' => '',
            'unrelated' => 'x',
        ];
        $parameters = array_map(static fn (string $name) => ['name' => $name], ['dry-run', 'product-limit', 'folder', 'products', 'languages', 'title', 'empty', 'missing']);

        self::assertSame([
            'dry-run' => true,
            'product-limit' => 5,
            'folder' => 12,
            'products' => [1, 2],
            'languages' => ['de', 'en'],
        ], InputObject::commandValues($values, $parameters));
    }
}
