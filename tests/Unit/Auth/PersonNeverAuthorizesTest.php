<?php

namespace Tests\Unit\Auth;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Linked accounts share a person, never permissions: roles, groups,
 * favorites, seeing announcements and app access stay per account (the
 * person may only group what was done, like mandatory reading). Outside the
 * linking code below, no PHP file of app/ or routes/ may look at the
 * person, so a new policy, gate, middleware or access rule that does
 * fails here. Comments are not code and are ignored.
 */
class PersonNeverAuthorizesTest extends TestCase
{
    private const PERSON = '/person_id|->person\b|\bperson\(|linkedAccounts|\bPerson\b|LinkedAccounts/';

    /**
     * The files that link or unlink accounts, and what each may mention:
     * null for anything. The sign-in classes only call the linking
     * service; they never read the person themselves.
     */
    private const ALLOWED = [
        'app/Auth/LinkedAccounts.php' => null,
        'app/Models/Person.php' => null,
        'app/Models/User.php' => null,
        'app/Http/Controllers/Account/LinkedAccountController.php' => ['linkedAccounts'],
        'app/Notifications/LinkedAccountNotifier.php' => ['Person', 'person_id'],
        'app/Audit/SecurityLog.php' => ['person_id'],
        'app/Auth/MicrosoftLogin.php' => ['LinkedAccounts', 'linkedAccounts'],
        'app/Http/Controllers/Auth/MicrosoftLoginController.php' => ['LinkedAccounts', 'linkedAccounts'],
        // Switching company is the one place where the person decides
        // something: which accounts may be switched to. The rule lives in
        // LinkedAccounts::canSwitch(); the controller only calls it, and
        // the switch is still a Microsoft sign-in with the target account.
        'app/Http/Controllers/Account/SwitchAccountController.php' => ['LinkedAccounts', 'linkedAccounts'],
        // The header switcher only lists what LinkedAccounts::switchTargets()
        // (canSwitch) allows; each entry is still a POST to the switch above.
        'app/View/Components/AccountSwitcher.php' => ['LinkedAccounts'],
        // «Cuentas vinculadas» lists the person's accounts and unlinks one;
        // which accounts it may touch is LinkedAccounts::canUnlink().
        'app/Http/Controllers/Account/AccountController.php' => ['LinkedAccounts', 'linkedAccounts'],
        // portal:unlink-account: an administrator unlinks through the same
        // service; the email only finds the row.
        'app/Console/Commands/UnlinkAccountCommand.php' => ['LinkedAccounts', 'linkedAccounts'],
        // Mandatory reading counts per person (Jhon, 2026-10-30): the
        // person only groups the reads («Leído el …», «X de Y personas»,
        // «Personas que faltan»), through LinkedAccounts::idsOfSamePerson()
        // and LinkedAccounts::PERSON_KEY. Who may see or confirm an
        // announcement is still per account (scopeVisibleTo,
        // AnnouncementPolicy), and nothing here reads person_id itself.
        'app/Models/Announcement.php' => ['LinkedAccounts'],
        // The Claude connector reads only for the accounts confirmed with
        // Microsoft when connecting; LinkedAccounts::stillLinked() may only
        // drop one that was unlinked since. The person never adds an
        // account to a connection.
        'app/Mcp/ConnectionAccounts.php' => ['LinkedAccounts'],
        // The consent screen only offers the linked accounts
        // (LinkedAccounts::switchTargets() and canSwitch()); each one still
        // needs a Microsoft sign-in of that very account
        // (App\Mcp\AccountConfirmation) before the connection may use it.
        'app/Mcp/ConsentAccounts.php' => ['LinkedAccounts'],
        // Delegations (docs/contrato-suplencias.md §2.4): the portal only
        // REJECTS a substitute that is another account of the same person
        // as the principal. SamePerson's answer is used only by
        // App\Delegations\DelegationActions to refuse a create or an edit;
        // it never authorizes anything (who may act is DelegationPolicy,
        // per account).
        'app/Delegations/SamePerson.php' => ['person_id'],
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function phpFiles(): array
    {
        $files = [];

        foreach (['app', 'routes'] as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root().'/'.$directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(self::root()) + 1));
                    $files[$path] = [$path];
                }
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function mentions(string $path): array
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents(self::root().'/'.$path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        preg_match_all(self::PERSON, $code, $matches);

        return array_values(array_unique($matches[0]));
    }

    #[DataProvider('phpFiles')]
    public function test_only_the_linking_code_looks_at_the_person(string $path): void
    {
        $allowed = array_key_exists($path, self::ALLOWED) ? self::ALLOWED[$path] : [];

        if ($allowed === null) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertSame(
            [],
            array_values(array_diff(self::mentions($path), $allowed)),
            "{$path} must not depend on linked accounts: they never authorize anything.",
        );
    }

    public function test_every_allowed_file_still_needs_to_be_allowed(): void
    {
        foreach (array_keys(self::ALLOWED) as $path) {
            $this->assertFileExists(self::root().'/'.$path);
            $this->assertNotSame([], self::mentions($path), "{$path} no longer looks at the person: take it off the list.");
        }
    }
}
