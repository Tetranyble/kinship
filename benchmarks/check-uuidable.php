<?php

// Standalone trait behavior check using an Eloquent-shaped test double.

namespace Illuminate\Database\Eloquent {
    class Model
    {
        protected array $fillable = ['name'];

        public mixed $uuid = null;

        public bool $uuidDirty = false;

        public static array $creatingCallbacks = [];

        public static array $updatingCallbacks = [];

        public function mergeFillable(array $fields): void
        {
            $this->fillable = array_values(array_unique(array_merge($this->fillable, $fields)));
        }

        public function getFillable(): array
        {
            return $this->fillable;
        }

        public static function creating(callable $callback): void
        {
            self::$creatingCallbacks[] = $callback;
        }

        public static function updating(callable $callback): void
        {
            self::$updatingCallbacks[] = $callback;
        }

        public function isDirty(string $field): bool
        {
            return $field === 'uuid' && $this->uuidDirty;
        }

        public function getAttribute(string $field): mixed
        {
            return $this->{$field};
        }

        public function setAttribute(string $field, mixed $value): static
        {
            $this->{$field} = $value;

            return $this;
        }

        public function getKeyName(): string
        {
            return 'id';
        }
    }
}

namespace {
    use Illuminate\Database\Eloquent\Model;
    use Tetranyble\Kinship\Concerns\Uuidable;

    function str(): object
    {
        return new class
        {
            public function ulid(): string
            {
                return '01JQY5G4X3V9M8N2B7K6C1D0EF';
            }
        };
    }
    require __DIR__.'/../src/Support/PublicUuid.php';
    require __DIR__.'/../src/Concerns/Uuidable.php';
    class ExampleModel extends Model
    {
        use Uuidable;

        public static function bootForTest(): void
        {
            static::bootUuidable();
        }
    }
    function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message);
        }
        echo "PASS: $message\n";
    }
    ExampleModel::bootForTest();
    $model = new ExampleModel;
    $model->initializeUuidable();
    $model->initializeUuidable();
    check($model->getFillable() === ['name', 'uuid'], 'Merge fillable without duplicates');
    check($model->getRouteKeyName() === 'uuid', 'Public route key');
    check($model->getKeyName() === 'id', 'Internal primary key unchanged');
    $callback = Model::$creatingCallbacks[0];
    $callback($model);
    check($model->uuid === '01JQY5G4X3V9M8N2B7K6C1D0EF', 'Generate missing ULID');
    $provided = new ExampleModel;
    $provided->uuid = '01JQY5G4X3V9M8N2B7K6C1D0EG';
    $callback($provided);
    check($provided->uuid === '01JQY5G4X3V9M8N2B7K6C1D0EG', 'Preserve supplied ULID');
    $invalid = ['', '123', 123, false, [], '550e8400-e29b-41d4-a716-446655440000', '81JQY5G4X3V9M8N2B7K6C1D0EF', '01JQY5G4X3V9M8N2B7K6C1D0EI', '01jqy5g4x3v9m8n2b7k6c1d0ef', "01JQY5G4X3V9M8N2B7K6C1D0EF\n"];
    foreach ($invalid as $value) {
        $model = new ExampleModel;
        $model->uuid = $value;
        $rejected = false;
        try {
            $callback($model);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        check($rejected, 'Reject invalid creation value: '.json_encode($value));
    }
    $update = Model::$updatingCallbacks[0];
    $provided->uuidDirty = true;
    $provided->uuid = '01JQY5G4X3V9M8N2B7K6C1D0EH';
    $update($provided);
    check($provided->uuid === '01JQY5G4X3V9M8N2B7K6C1D0EH', 'Valid explicit update preserved');
    foreach ([null, ...$invalid] as $value) {
        $provided->uuid = $value;
        $rejected = false;
        try {
            $update($provided);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        check($rejected, 'Reject invalid update value: '.json_encode($value));
    }
    $provided->uuidDirty = false;
    $update($provided);
    check(true, 'Unrelated update does not revalidate unchanged UUID');
}
