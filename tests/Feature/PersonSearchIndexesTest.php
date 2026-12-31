<?php

use App\Concerns\SearchesText;
use App\Models\Contact;
use Pest\Expectation;

test('every expression the person search matches on has a trigram index', function () {
    $search = new class
    {
        use SearchesText;

        public function sql(): string
        {
            return $this->wherePersonContains(Contact::query(), 'ada')->toSql();
        }
    };
    $migration = file_get_contents(database_path('migrations/2026_12_11_183242_add_person_search_trigram_indexes.php'));

    preg_match_all('/LOWER\((.+?)\) LIKE/', $search->sql(), $searched);

    expect($searched[1])->not->toBeEmpty()
        ->each(fn (Expectation $expression) => expect($migration)->toContain("lower({$expression->value})"));
});
