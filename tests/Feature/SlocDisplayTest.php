<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Both Outgoing menus show an "SO No" column. The numbers must be real: the SO
 * recorded on that document, or -- when the row stands for a whole family -- one
 * recorded on its members. A wrong number is worse than an empty one, because
 * nothing on screen says it is wrong.
 */
class SlocDisplayTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', '101')->firstOrFail());
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    public function test_outgoing_confirmation_sloc_is_never_wrong(): void
    {
        $this->assertSlocIsTruthful('delivery/searchAPI', 'Outgoing Confirmation');
    }

    public function test_outgoing_menu_sloc_is_never_wrong(): void
    {
        $this->assertSlocIsTruthful('delivery/unconfirmed', 'Outgoing');
    }

    private function assertSlocIsTruthful(string $uri, string $label): void
    {
        $r = $this->postJson($uri, ['searchBy' => '', 'searchValue' => '']);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        $rows = $r->json('data');
        $this->assertNotEmpty($rows, "{$label} list must not be empty.");

        $db = DB::connection(self::CG);
        $recorded = [];   // doc  => SO numbers on that document
        $family = [];     // base => SO numbers anywhere in the family
        $hollow = [];     // base => true when the family has no detail row at all

        foreach ($db->select("SELECT TDLVORDDETA_DLVCD d, TDLVORDDETA_SLOCD s FROM T_DLVORDDETA WHERE TDLVORDDETA_BRANCH = 101 GROUP BY d, s") as $x) {
            $recorded[$x->d][] = $x->s;
            $family[explode('/', $x->d)[0]][] = $x->s;
        }

        $wrong = $empty = $shown = 0;

        foreach ($rows as $row) {
            $this->assertArrayHasKey('TDLVORD_SLOC', $row, "{$label}: missing SO column.");

            $doc = $row['TDLVORD_DLVCD'];
            $base = explode('/', $doc)[0];
            $sloc = trim((string) $row['TDLVORD_SLOC']);

            if ($sloc === '') {
                $empty++;
                // Only legitimate when nothing at all links this family to an SO.
                $this->assertArrayNotHasKey($base, $family, "{$label}: {$doc} has details but shows no SO.");
                continue;
            }

            $shown++;
            $allowed = array_merge($recorded[$doc] ?? [], $family[$base] ?? []);
            if (! in_array($sloc, $allowed, true)) {
                $wrong++;
                $this->fail("{$label}: {$doc} shows {$sloc}, which is not an SO of that document or its family. Allowed: " . (implode(', ', array_unique($allowed)) ?: 'none'));
            }
        }

        fwrite(STDERR, sprintf(
            "\n%s: %d rows, %d show an SO, %d empty (families with no detail rows)\n",
            $label,
            count($rows),
            $shown,
            $empty
        ));
    }
}
