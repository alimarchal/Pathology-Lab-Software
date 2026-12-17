<?php

namespace Tests\Feature\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Every model must point at a real table, and every declared relation must build a valid query. */
class ModelSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_model_and_relation_is_queryable(): void
    {
        $count = 0;

        foreach ($this->modelClasses() as $class) {
            /** @var Model $model */
            $model = new $class;
            $class::withoutGlobalScopes()->limit(1)->get();
            $count++;

            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getFileName() !== (new ReflectionClass($class))->getFileName() || $method->getNumberOfParameters() > 0 || ! $method->hasReturnType()) {
                    continue;
                }

                $type = (string) $method->getReturnType();
                if (! is_subclass_of($type, Relation::class)) {
                    continue;
                }

                $this->assertNotEmpty($model->{$method->name}()->toSql(), "{$class}::{$method->name}");
            }
        }

        $this->assertGreaterThanOrEqual(65, $count);
    }

    /** @return list<class-string<Model>> */
    private function modelClasses(): array
    {
        $classes = [];

        foreach ((new Finder)->files()->in(app_path('Models'))->exclude(['Concerns', 'Scopes'])->name('*.php') as $file) {
            $relative = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $classes[] = 'App\\Models\\'.$relative;
        }

        return $classes;
    }
}
