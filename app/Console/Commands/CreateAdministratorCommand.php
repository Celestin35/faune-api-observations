<?php

namespace App\Console\Commands;

use App\Services\Accounts\AccountManager;
use App\Services\Accounts\AccountRules;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CreateAdministratorCommand extends Command
{
    protected $signature = 'biodiversity:create-admin';

    protected $description = 'Crée le premier administrateur et lui rattache les données historiques';

    public function handle(AccountManager $accounts): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Cette commande exige un terminal interactif.');

            return self::FAILURE;
        }
        if (DB::table('account_settings')->where('id', 1)->whereNotNull('initialized_at')->exists()) {
            $this->error('Le premier administrateur existe déjà.');

            return self::FAILURE;
        }

        $username = strtolower(trim((string) $this->ask('Nom d’utilisateur')));
        $password = $this->secret('Mot de passe', false);
        $confirmation = $this->secret('Confirmer le mot de passe', false);
        $validator = Validator::make(
            ['username' => $username, 'password' => $password, 'password_confirmation' => $confirmation],
            ['username' => AccountRules::username(), 'password' => [...AccountRules::password(), 'confirmed']],
        );
        if ($validator->fails()) {
            $this->error('Utilisez un identifiant de 3 à 40 caractères (lettres, chiffres, point, tiret ou soulignement) et confirmez un mot de passe de 15 à 128 caractères.');

            return self::FAILURE;
        }

        try {
            $admin = $accounts->bootstrap($username, $password);
        } catch (UniqueConstraintViolationException) {
            $this->error('Cet identifiant est déjà utilisé.');

            return self::FAILURE;
        } catch (HttpException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $accounts->audit('bootstrapped', $admin->id);
        $this->info('Administrateur créé et données historiques rattachées.');

        return self::SUCCESS;
    }
}
