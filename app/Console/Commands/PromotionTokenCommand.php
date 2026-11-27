<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PromotionTokenGate;
use Illuminate\Console\Command;

class PromotionTokenCommand extends Command
{
    protected $signature = 'promotion:token
        {user : User id or email}
        {--abilities= : Comma-separated abilities (default: read,apply)}
        {--name=promotion-agent : Token name}';

    protected $description = 'Mint a Sanctum personal access token with promotion abilities for MCP/agents';

    public function handle(): int
    {
        $userArg = (string) $this->argument('user');
        $user = is_numeric($userArg)
            ? User::query()->find((int) $userArg)
            : User::query()->where('email', $userArg)->first();

        if (! $user) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $raw = $this->option('abilities');
        if (is_string($raw) && trim($raw) !== '') {
            $abilities = array_values(array_filter(array_map('trim', explode(',', $raw))));
        } else {
            $abilities = [PromotionTokenGate::READ, PromotionTokenGate::APPLY];
        }

        $allowed = [
            PromotionTokenGate::READ,
            PromotionTokenGate::APPLY,
            PromotionTokenGate::PUBLISH,
        ];
        foreach ($abilities as $ability) {
            if (! in_array($ability, $allowed, true)) {
                $this->error("Unknown ability: {$ability}");

                return self::FAILURE;
            }
        }

        $token = $user->createToken((string) $this->option('name'), $abilities);

        $this->info('Token created for '.$user->email);
        $this->line('Abilities: '.implode(', ', $abilities));
        $this->newLine();
        $this->line($token->plainTextToken);
        $this->newLine();
        $this->warn('Store this token in MCP env (CREDOCODE_TOKEN). It will not be shown again.');

        return self::SUCCESS;
    }
}
