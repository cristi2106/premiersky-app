<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Sets an admin's password from the terminal. The password is only ever typed
 * at a hidden prompt -- it is never accepted as an argument (which would land
 * in shell history) and never written to code, .env or git.
 */
class AdminPassword extends Command
{
    protected $signature = 'admin:password
                            {--email=office@premiersky.ro : The account whose password to change}
                            {--keep-sessions : Do not sign out existing sessions}';

    protected $description = 'Change an admin password (prompts with hidden input)';

    public function handle(): int
    {
        $email = (string) $this->option('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user with email {$email}.");

            return self::FAILURE;
        }

        $this->info("Changing password for {$user->name} <{$user->email}>");

        for ($try = 1; $try <= 3; $try++) {
            $password = (string) $this->secret('New password (min. 12 characters, hidden)');
            $confirm = (string) $this->secret('Repeat new password');

            if ($password !== $confirm) {
                $this->error('The two passwords do not match.');

                continue;
            }

            $validator = Validator::make(
                ['password' => $password],
                ['password' => ['required', Password::min(12)]],
            );

            if ($validator->fails()) {
                foreach ($validator->errors()->all() as $message) {
                    $this->error($message);
                }

                continue;
            }

            // The model's 'hashed' cast hashes it; a new remember_token kills
            // every "remember me" cookie issued with the old password.
            $user->forceFill([
                'password' => $password,
                'remember_token' => null,
            ])->save();

            if (! $this->option('keep-sessions') && config('session.driver') === 'database') {
                $count = DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
                $this->line("Signed out {$count} existing session(s).");
            }

            $this->info('Password updated.');

            return self::SUCCESS;
        }

        $this->error('Too many failed tries; password not changed.');

        return self::FAILURE;
    }
}
