<?php
/** Nachgebautes Pterodactyl für tests/update.sh: genau die Aufrufe, die deploy/pterodactyl-eggs.php benutzt. */

namespace Illuminate\Contracts\Console {
    interface Kernel
    {
    }
}

namespace Illuminate\Http {
    final class UploadedFile
    {
        public function __construct(public string $path, string $name, string $type, ?int $error, public bool $test)
        {
        }
    }
}

namespace Pterodactyl\Models {
    abstract class Tabelle
    {
        public function __construct(public int $id = 0, public string $name = '')
        {
        }

        public static function query(): Abfrage
        {
            return new Abfrage(static::class);
        }

        public static function daten(?array $neu = null): array
        {
            $neu === null || file_put_contents(getcwd() . '/db.json', json_encode($neu, JSON_UNESCAPED_SLASHES));

            return json_decode(file_get_contents(getcwd() . '/db.json'), true);
        }
    }
    final class Egg extends Tabelle
    {
    }
    final class Nest extends Tabelle
    {
        public function delete(): void
        {
            $d = self::daten();
            unset($d['nests'][$this->id]);
            self::daten($d);
        }
    }
    final class Abfrage
    {
        private array $wo = [];

        public function __construct(private string $klasse)
        {
        }

        public function where(string $feld, mixed $wert): self
        {
            $this->wo = [$feld, $wert];

            return $this;
        }

        public function first(): ?Nest
        {
            $id = array_search($this->wo[1], Nest::daten()['nests'], true);

            return $id === false ? null : new Nest((int) $id, $this->wo[1]);
        }

        public function exists(): bool
        {
            return in_array($this->wo[1], array_column(Egg::daten()['eggs'], 'nest'), true);
        }

        public function find(int $id): ?Tabelle
        {
            $d = Egg::daten();
            $name = $this->klasse === Egg::class ? ($d['eggs'][$id]['name'] ?? null) : ($d['nests'][$id] ?? null);

            return $name === null ? null : new ($this->klasse)($id, $name);
        }

        public function findOrFail(int $id): Tabelle
        {
            return $this->find($id) ?? throw new \RuntimeException('Nicht gefunden');
        }
    }
}

namespace Pterodactyl\Services\Eggs {
    use Pterodactyl\Models\Egg;

    final class EggDeletionService
    {
        public function handle(int $id): void
        {
            $d = Egg::daten();
            if (isset($d['eggs'][$id]['server'])) {
                throw new \RuntimeException('Es gibt noch Server');
            }
            unset($d['eggs'][$id]);
            Egg::daten($d);
        }
    }
}

namespace Pterodactyl\Services\Eggs\Sharing {
    use Illuminate\Http\UploadedFile;
    use Pterodactyl\Models\Egg;

    final class EggImporterService
    {
        public function handle(UploadedFile $datei, int $nest): void
        {
            $json = file_get_contents($datei->path);
            if (json_decode($json, true)['meta'] === 0) {
                throw new \RuntimeException('Format unbekannt');
            }
            $d = Egg::daten();
            $d['eggs'][] = ['nest' => $nest, 'name' => json_decode($json, true)['name'] ?? 'Ohne Namen', 'json' => $json];
            Egg::daten($d);
        }
    }
    final class EggUpdateImporterService
    {
        public function handle(Egg $egg, UploadedFile $datei): void
        {
            $d = Egg::daten();
            $d['eggs'][$egg->id]['json'] = file_get_contents($datei->path);
            Egg::daten($d);
        }
    }
}

namespace Pterodactyl\Services\Nests {
    use Pterodactyl\Models\Nest;

    final class NestCreationService
    {
        public function handle(array $daten): Nest
        {
            $d = Nest::daten();
            $d['nests'][] = $daten['name'];
            Nest::daten($d);

            return new Nest((int) array_key_last($d['nests']), $daten['name']);
        }
    }
}

namespace {
    final class Panel
    {
        public function make(string $klasse): object
        {
            return $klasse === \Illuminate\Contracts\Console\Kernel::class ? new class {
                public function bootstrap(): void
                {
                }
            } : new $klasse();
        }
    }
}
