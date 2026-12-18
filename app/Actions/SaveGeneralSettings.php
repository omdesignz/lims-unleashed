<?php

namespace App\Actions;

use App\Http\Requests\GeneralSettingsRequest;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Settings\GeneralSettings;
use App\Support\DocumentSignature;
use Illuminate\Container\Container;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ValidatedInput;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Throwable;

class SaveGeneralSettings
{
    public const LOG = 'general_settings';

    public function __construct(private readonly Container $container, private readonly SettingsCacheFactory $cacheFactory) {}

    /** @param array<string,mixed>|ValidatedInput $input */
    public function handle(int $actorId, array|ValidatedInput $input): void
    {
        if ($input instanceof ValidatedInput) {
            $data = $input->all();
        } else {
            $request = new GeneralSettingsRequest;
            $data = Validator::make($request->normalizeSettings($input), $request->rules(), [], $request->attributes())->validate();
        }

        $revision = $data['settings_revision'];
        unset($data['settings_revision']);
        $this->persist($actorId, $revision, $data);
    }

    public function replaceLogo(int $actorId, string $revision, ?UploadedFile $file): void
    {
        $storage = Storage::disk(GeneralSettings::LOGO_DISK);
        $path = $file?->store('branding', GeneralSettings::LOGO_DISK);
        abort_if($path === false, 500, 'Não foi possível guardar o logótipo.');

        try {
            $previous = $this->persist($actorId, $revision, ['app_document_logo' => $path]);
        } catch (Throwable $exception) {
            if ($path) {
                $storage->delete($path);
            }

            throw $exception;
        }

        if ($previous && $previous !== $path && str_starts_with($previous, 'branding/')) {
            $storage->delete($previous);
        }
    }

    /**
     * Keep the previous file available until the new settings and their history are committed.
     *
     * @param  array<string,mixed>  $data
     */
    private function persist(int $actorId, string $revision, array $data): ?string
    {
        $repository = (new GeneralSettings)->getRepository();
        abort_unless($repository instanceof DatabaseSettingsRepository, 409, 'A configuração requer armazenamento transaccional.');
        abort_if($this->cacheFactory->build(GeneralSettings::repository())->isEnabled(), 409,
            'A configuração transaccional não permite cache de valores.');
        $connection = $repository->getBuilder()->getConnection();
        abort_unless($connection->getName() === (new User)->getConnection()->getName(), 409,
            'A configuração e a autorização requerem a mesma ligação transaccional.');

        try {
            return $connection->transaction(function () use ($repository, $actorId, $revision, $data): ?string {
                $repository->getBuilder()->where('group', GeneralSettings::group())->orderBy('id')->lockForUpdate()->get();
                $actor = $this->authorize($actorId);
                $settings = (new GeneralSettings)->refresh();
                $before = $settings->toArray();
                $fields = array_keys(array_filter($data, fn ($value, $name) => $value !== $before[$name], ARRAY_FILTER_USE_BOTH));
                if (! $fields) {
                    return $before['app_document_logo'];
                }
                if (! hash_equals($settings->revision(), $revision)) {
                    throw ValidationException::withMessages([
                        'settings_revision' => 'As definições mudaram noutra sessão. Recarregue a página depois de copiar as alterações que pretende conservar.',
                    ]);
                }

                abort_if(array_intersect($fields, $settings->getLockedProperties()) !== [], 409,
                    'Uma definição seleccionada está bloqueada. Nenhuma alteração foi guardada.');
                $expected = [...$before, ...$data];
                if (array_intersect($fields, ['app_private_key', 'app_public_key'])
                    && ! app(DocumentSignature::class)->ready($expected['app_private_key'], $expected['app_public_key'])) {
                    throw ValidationException::withMessages([
                        'app_private_key' => 'A assinatura de teste falhou. Confirme que as duas chaves RSA em formato PEM formam um par válido.',
                    ]);
                }

                $settings->fill($data)->save();
                $properties = ['fields' => $fields, 'previous_revision' => $revision, 'revision' => $settings->revision()];
                $audit = activity(self::LOG)->causedBy($actor)->event('updated')
                    ->withProperties($properties)->log('Actualizou as definições gerais.');
                if (! ISOActivityLog::matchesRecord($audit, [
                    'log_name' => self::LOG, 'event' => 'updated', 'causer_id' => $actorId, 'causer_type' => $actor->getMorphClass(),
                    'subject_type' => null, 'subject_id' => null, 'properties' => $properties,
                ])) {
                    throw ValidationException::withMessages(['history' => 'Não foi possível registar o histórico. As definições foram preservadas.']);
                }

                $saved = new GeneralSettings;
                abort_unless($saved->toArray() === $expected && $saved->revision() === $properties['revision'], 409,
                    'Não foi possível confirmar as definições guardadas.');
                $this->authorize($actorId);

                return $before['app_document_logo'];
            });
        } finally {
            $this->container->forgetInstance(GeneralSettings::class);
        }
    }

    private function authorize(int $actorId): User
    {
        $actor = User::query()->where('is_active', true)->whereNotNull('email_verified_at')->lockForUpdate()->find($actorId);
        abort_unless($actor?->can('edit_settings'), 403);

        return $actor;
    }
}
