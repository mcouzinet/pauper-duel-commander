<?php

use PHPUnit\Framework\TestCase;

/**
 * Rules under test (see DeckValidator docblock):
 *   1 commander required + found   5 all cards found on Scryfall
 *   2 commander is a Creature      6 no duplicates except basic lands
 *   3 commander is uncommon        7 Pauper legality
 *   4 deck size 99 / 98            8 color identity
 *                                  9 ban list
 *
 * Fixture cards (real Scryfall data, see tests/fixtures/scryfall/):
 *   Mother of Runes    uncommon Creature, W       -> legal commander
 *   Gorilla Shaman     uncommon Creature, R       -> legal partner
 *   Bastion Protector  rare Creature, W           -> banned as commander (*)
 *   Balance            mythic Sorcery, W          -> pauper not_legal
 *   Plains             Basic Land, W, legal       -> filler for a mono-W deck
 *   Prophetic Prism    common Artifact, colorless -> non-basic filler
 *   Lightning Bolt     R, pauper legal            -> off-colour for a W commander
 *   Goliath Paladin    common Creature, W, legal  -> banned in deck (*)
 *   Snow-Covered Plains "Basic Snow Land - Plains" -> basic, but not "Basic Land"
 *
 * (*) on the test ban list, tests/fixtures/banlist.json, not the committee's:
 * Bastion Protector has since been unbanned for real.
 *
 * Each fixture isolates one rule: Lightning Bolt is Pauper-legal so it can only
 * trip rule 8, Goliath Paladin is legal and on-colour so it can only trip rule 9.
 *
 * Rule 5 is not covered here: an unresolvable name is by definition absent from the
 * fixture cache, so asserting on it would make the suite hit the live Scryfall API.
 * Covering it means stubbing ScryfallService::$transport, as ScryfallServiceTest does.
 */
class DeckValidatorTest extends TestCase
{
    const COMMANDER = 'Mother of Runes';
    const PARTNER   = 'Gorilla Shaman';

    protected function tearDown(): void
    {
        DeckValidator::$banlist_path = null;
        DeckValidator::$locale = 'fr';
    }

    /**
     * Build an MTGO-format decklist from ['Card name' => quantity].
     */
    private function deck(array $cards): string
    {
        $lines = [];
        foreach ($cards as $name => $qty) {
            $lines[] = $qty . ' ' . $name;
        }
        return implode("\n", $lines);
    }

    /**
     * A 99-card mono-white deck that breaks no rule.
     */
    private function validDeck(): string
    {
        return $this->deck(['Plains' => 99]);
    }

    private function ruleNames(array $result): array
    {
        return array_column($result['errors'], 'rule');
    }

    // -- Happy paths ---------------------------------------------------------

    public function testValidDeckPasses(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', $this->validDeck());

        $this->assertSame([], $result['errors'], 'expected no errors');
        $this->assertTrue($result['is_valid']);
        $this->assertSame(99, $result['stats']['total_cards']);
        $this->assertSame(1, $result['stats']['unique_cards']);
    }

    public function testValidDeckWithPartnerPasses(): void
    {
        // With a partner the deck is 98 cards, and the colour identity widens to WR.
        $result = DeckValidator::validate(self::COMMANDER, self::PARTNER, $this->deck(['Plains' => 98]));

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['is_valid']);
        $this->assertSame(98, $result['stats']['total_cards']);
    }

    public function testCommanderListedInTheDeckIsNotCounted(): void
    {
        // Moxfield or Arena exports put the commander in the list: 1 + 99 is legal.
        $text = "Commander\n1 " . self::COMMANDER . " (SET) 1\n\nDeck\n" . $this->validDeck();
        $result = DeckValidator::validate(self::COMMANDER, '', $text);

        $this->assertSame([], $result['errors']);
        $this->assertSame(99, $result['stats']['total_cards']);
    }

    public function testCardLegalUnderPartnerColorIdentity(): void
    {
        // Lightning Bolt is illegal under a mono-W commander but legal once a red
        // partner widens the identity — this is what makes rule 8 partner-aware.
        $deck = $this->deck(['Plains' => 97, 'Lightning Bolt' => 1]);

        $solo = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Lightning Bolt' => 1]));
        $this->assertContains('color_identity', $this->ruleNames($solo));

        $withPartner = DeckValidator::validate(self::COMMANDER, self::PARTNER, $deck);
        $this->assertNotContains('color_identity', $this->ruleNames($withPartner));
    }

    // -- Rule 1: commander required / found ----------------------------------

    public function testMissingCommanderIsRejected(): void
    {
        $result = DeckValidator::validate('', '', $this->validDeck());

        $this->assertFalse($result['is_valid']);
        $this->assertSame(['commander'], $this->ruleNames($result));
        $this->assertNull($result['stats']);
    }

    public function testEmptyDecklistIsRejected(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', '');

        $this->assertFalse($result['is_valid']);
        $this->assertSame(['format'], $this->ruleNames($result));
    }

    // -- Rule 2: commander type ----------------------------------------------

    public function testNonCreatureCommanderIsRejected(): void
    {
        // Balance is a Sorcery — not a creature, vehicle or spacecraft.
        $result = DeckValidator::validate('Balance', '', $this->validDeck());

        $this->assertFalse($result['is_valid']);
        $this->assertContains('commander_type', $this->ruleNames($result));
    }

    /**
     * The command zone is not restricted to creatures: the format framing
     * document admits Vehicles and Spacecraft on the same terms.
     */
    public function testVehicleCommanderIsAcceptedOnType(): void
    {
        $result = DeckValidator::validate("Smuggler's Copter", '', $this->deck(['Island' => 99]));

        $this->assertNotContains('commander_type', $this->ruleNames($result));
        // ...but it has never been uncommon, so rule 3 still rejects it.
        $this->assertContains('commander_rarity', $this->ruleNames($result));
    }

    public function testSpacecraftCommanderIsAccepted(): void
    {
        // Fell Gravship is an uncommon Spacecraft: eligible on both type and rarity.
        $result = DeckValidator::validate('Fell Gravship', '', $this->deck(['Swamp' => 99]));

        $this->assertNotContains('commander_type', $this->ruleNames($result));
        $this->assertNotContains('commander_rarity', $this->ruleNames($result));
    }

    /**
     * Rule 2.4 lists Background among the eligible commander types. Inspiring
     * Leader is an uncommon Background and the partner of the deck that won
     * Anim'Magic #3, listed on this site — the validator used to reject it on
     * type because a Background is an Enchantment, not a creature.
     */
    public function testBackgroundPartnerIsAcceptedOnType(): void
    {
        $result = DeckValidator::validate(
            self::COMMANDER,
            'Inspiring Leader',
            $this->deck(['Plains' => 98])
        );

        $this->assertNotContains('commander_type', $this->ruleNames($result));
        $this->assertNotContains('commander_rarity', $this->ruleNames($result));
    }

    // -- Rule 3: commander must have been uncommon at least once -------------

    public function testCommanderNeverPrintedAtUncommonIsRejected(): void
    {
        // Grave Titan is a creature that only exists at mythic.
        $result = DeckValidator::validate('Grave Titan', '', $this->deck(['Swamp' => 99]));

        $this->assertFalse($result['is_valid']);
        $this->assertContains('commander_rarity', $this->ruleNames($result));
    }

    /**
     * Regression: the rule is "has ever been uncommon", not "this printing is
     * uncommon". Baleful Strix defaults to rare on Scryfall but has an uncommon
     * printing, and is a legal commander played in the tournaments listed on the
     * site — the validator used to reject it.
     */
    public function testCommanderWithAnUncommonReprintIsAccepted(): void
    {
        $result = DeckValidator::validate('Baleful Strix', '', $this->deck(['Island' => 99]));

        $this->assertNotContains('commander_rarity', $this->ruleNames($result));
    }

    /**
     * The flip side of the rule above: Arena rebalances rarities for its own
     * play patterns, so an Arena-only uncommon does not make a card eligible.
     * Abhorrent Overlord is rare in every paper and MTGO printing.
     */
    public function testArenaOnlyUncommonPrintingDoesNotQualify(): void
    {
        $result = DeckValidator::validate('Abhorrent Overlord', '', $this->deck(['Swamp' => 99]));

        $this->assertContains('commander_rarity', $this->ruleNames($result));
    }

    // -- Rule 4: deck size ---------------------------------------------------

    public function testDeckSizeMustBe99WithoutPartner(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98]));

        $this->assertFalse($result['is_valid']);
        $this->assertContains('deck_size', $this->ruleNames($result));
    }

    public function testDeckSizeMustBe98WithPartner(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, self::PARTNER, $this->deck(['Plains' => 99]));

        $this->assertFalse($result['is_valid']);
        $this->assertContains('deck_size', $this->ruleNames($result));
    }

    // -- Rule 6: no duplicates except basic lands ----------------------------

    public function testDuplicateNonBasicIsRejected(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 97, 'Prophetic Prism' => 2]));

        $this->assertFalse($result['is_valid']);
        $this->assertContains('duplicates', $this->ruleNames($result));
    }

    public function testDuplicateSplitAcrossLinesIsRejected(): void
    {
        $text = $this->deck(['Plains' => 97, 'Prophetic Prism' => 1]) . "\n1 Prophetic Prism";
        $result = DeckValidator::validate(self::COMMANDER, '', $text);

        $this->assertFalse($result['is_valid']);
        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('duplicates', $errors);
        $this->assertSame(['Prophetic Prism (2 copies)'], $errors['duplicates']['cards']);
    }

    public function testDuplicateBasicLandIsAllowed(): void
    {
        // 99 Plains is the valid deck above — asserted here as the explicit
        // counterpart to testDuplicateNonBasicIsRejected.
        $result = DeckValidator::validate(self::COMMANDER, '', $this->validDeck());

        $this->assertNotContains('duplicates', $this->ruleNames($result));
    }

    // -- Rule 7: Pauper legality ---------------------------------------------

    public function testCardNeverPrintedAtCommonIsRejected(): void
    {
        // Balance: legalities.pauper === 'not_legal'.
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Balance' => 1]));

        $this->assertFalse($result['is_valid']);
        $this->assertContains('rarity', $this->ruleNames($result));
    }

    // -- Rule 8: color identity ----------------------------------------------

    public function testOffColorCardIsRejected(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Lightning Bolt' => 1]));

        $this->assertFalse($result['is_valid']);

        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('color_identity', $errors);
        $this->assertSame(['Lightning Bolt'], $errors['color_identity']['cards']);
    }

    // -- Rule 9: ban list ----------------------------------------------------

    public function testBannedCardInDeckIsRejected(): void
    {
        // Goliath Paladin is common, white and Pauper-legal, so the ban list is the
        // only thing that can reject it.
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Goliath Paladin' => 1]));

        $this->assertFalse($result['is_valid']);

        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('ban_list', $errors);
        $this->assertSame(['Goliath Paladin'], $errors['ban_list']['cards']);
    }

    /**
     * La règle 9 comparait le nom tel qu'écrit : une carte bannie passait sous
     * toute graphie que Scryfall résout quand même. « Goliath-Paladin » tombe
     * sur la même entrée de cache (même clé) et donc sur la vraie carte.
     */
    public function testBannedCardUnderANonCanonicalNameIsRejected(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Goliath-Paladin' => 1]));

        $this->assertFalse($result['is_valid']);

        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('ban_list', $errors);
        $this->assertSame(['Goliath-Paladin'], $errors['ban_list']['cards']);
    }

    /**
     * Un nom traduit est résolu par la recherche toutes langues de Scryfall
     * (fixture : réponse réelle de `!"Protectrice du bastion" lang:any`) ; la
     * carte porte son nom anglais, c'est lui qui doit tomber sur la ban list.
     */
    public function testBannedCommanderUnderItsTranslatedNameIsRejected(): void
    {
        $result = DeckValidator::validate('Protectrice du bastion', '', $this->validDeck());

        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('ban_list', $errors);
        $this->assertSame(['Protectrice du bastion'], $errors['ban_list']['cards']);
    }

    public function testBannedCommanderIsRejected(): void
    {
        $result = DeckValidator::validate('Bastion Protector', '', $this->validDeck());

        $this->assertFalse($result['is_valid']);

        $errors = array_column($result['errors'], null, 'rule');
        $this->assertArrayHasKey('ban_list', $errors);
        $this->assertSame(['Bastion Protector'], $errors['ban_list']['cards']);
    }

    /**
     * Regression: the ban list used to be skipped with a warning when it could not
     * be loaded, so a deck full of banned cards came back is_valid = true. The
     * deployed path was wrong, so this was the live behaviour in production.
     */
    public function testValidationFailsLoudlyWhenBanListIsUnavailable(): void
    {
        DeckValidator::$banlist_path = '/nonexistent/banlist.json';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ban list not found');

        DeckValidator::validate(self::COMMANDER, '', $this->deck(['Plains' => 98, 'Goliath Paladin' => 1]));
    }

    // ---- Message locale ---------------------------------------------------

    /**
     * The endpoint answers in French by default, so nothing that already calls it
     * changes behaviour.
     */
    public function test_messages_default_to_french(): void
    {
        $result = DeckValidator::validate('', '', '1 Plains');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('Le nom du general est obligatoire.', $result['errors'][0]['message']);
    }

    /**
     * With locale=en the same rule reports in English. The EN page used to render
     * English rule labels wrapped around French sentences.
     */
    public function test_messages_can_be_english(): void
    {
        DeckValidator::$locale = 'en';
        $result = DeckValidator::validate('', '', '1 Plains');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('The commander name is required.', $result['errors'][0]['message']);
    }

    /** Placeholders are filled in whichever language is selected. */
    public function test_english_messages_interpolate_values(): void
    {
        DeckValidator::$locale = 'en';
        $result = DeckValidator::validate(self::COMMANDER, '', '1 Plains');

        $sizeError = null;
        foreach ($result['errors'] as $error) {
            if ($error['rule'] === 'deck_size') {
                $sizeError = $error;
            }
        }

        $this->assertNotNull($sizeError, 'expected a deck_size error for a one-card deck');
        $this->assertSame(
            'The deck holds 1 card(s). A PDC deck must hold 99 cards (plus 1 commander).',
            $sizeError['message']
        );
    }

    /** Italian is a full third catalogue, not a French page with translated labels. */
    public function test_messages_can_be_italian(): void
    {
        DeckValidator::$locale = 'it';
        $result = DeckValidator::validate('', '', '1 Plains');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('Il nome del comandante è obbligatorio.', $result['errors'][0]['message']);
    }

    /** Placeholders survive the Italian catalogue too. */
    public function test_italian_messages_interpolate_values(): void
    {
        DeckValidator::$locale = 'it';
        $result = DeckValidator::validate(self::COMMANDER, '', '1 Plains');

        $sizeError = null;
        foreach ($result['errors'] as $error) {
            if ($error['rule'] === 'deck_size') {
                $sizeError = $error;
            }
        }

        $this->assertNotNull($sizeError, 'expected a deck_size error for a one-card deck');
        $this->assertSame(
            'Il mazzo contiene 1 carta/e. Un mazzo PDC deve contenerne 99 carte (più 1 comandante).',
            $sizeError['message']
        );
    }

    /**
     * Every id carries every locale.
     *
     * The catalogue is edited by hand, so a message added in French only would
     * silently answer an Italian caller in French. The fallback chain exists for
     * runtime safety, not as licence to leave holes.
     */
    public function test_every_message_exists_in_every_locale(): void
    {
        foreach (DeckValidator::MESSAGES as $id => $entry) {
            foreach (array('fr', 'en', 'it') as $locale) {
                $this->assertArrayHasKey(
                    $locale,
                    $entry,
                    sprintf('message "%s" has no %s translation', $id, $locale)
                );
            }
        }
    }

    /** An unknown locale falls back to French rather than blanking the message. */
    public function test_unknown_locale_falls_back_to_french(): void
    {
        DeckValidator::$locale = 'de';
        $result = DeckValidator::validate('', '', '1 Plains');

        $this->assertSame('Le nom du general est obligatoire.', $result['errors'][0]['message']);
    }

    // ---- Basic lands ------------------------------------------------------

    /**
     * Snow-covered basics are basic lands, so rule 2.2 lets a deck run several.
     *
     * They were rejected as duplicates: the check matched the literal string
     * "Basic Land" against a type line that reads "Basic Snow Land - Plains",
     * where "Snow" sits between the two words.
     */
    public function test_snow_covered_basics_may_be_duplicated(): void
    {
        $decklist = "20 Snow-Covered Plains\n" . self::filler(79);
        $result = DeckValidator::validate(self::COMMANDER, '', $decklist);

        $this->assertSame([], self::rulesOf($result), 'a deck of snow-covered basics should raise nothing');
    }

    /** Plain basics keep working, of course. */
    public function test_plain_basics_may_be_duplicated(): void
    {
        $decklist = "20 Plains\n" . self::filler(79);
        $result = DeckValidator::validate(self::COMMANDER, '', $decklist);

        $this->assertSame([], self::rulesOf($result));
    }

    /** A non-basic in multiple copies is still a duplicate. */
    public function test_non_basic_duplicates_are_still_rejected(): void
    {
        $decklist = "2 Prophetic Prism\n" . self::filler(97);
        $result = DeckValidator::validate(self::COMMANDER, '', $decklist);

        $this->assertContains('duplicates', self::rulesOf($result));
    }

    /**
     * Hare Apparent reads "A deck can have any number of cards named Hare
     * Apparent". Card text overrides the singleton rule, so this is not a
     * duplicate — it used to be rejected as one.
     */
    public function test_a_card_allowing_any_number_of_copies_may_be_duplicated(): void
    {
        $result = DeckValidator::validate(self::COMMANDER, '', "8 Hare Apparent\n" . self::filler(91));

        $this->assertSame([], self::rulesOf($result));
    }

    /** Seven Dwarves allows "up to seven": the eighth copy is a duplicate again. */
    public function test_a_copy_cap_printed_on_the_card_is_enforced(): void
    {
        // Seven Dwarves is red: the Gorilla Shaman partner puts it in identity.
        $seven = DeckValidator::validate(self::COMMANDER, self::PARTNER, "7 Seven Dwarves\n" . self::filler(91));
        $eight = DeckValidator::validate(self::COMMANDER, self::PARTNER, "8 Seven Dwarves\n" . self::filler(90));

        $this->assertSame([], self::rulesOf($seven));
        $this->assertSame(['duplicates'], self::rulesOf($eight));
    }

    /** Rule codes raised by a validation, deduplicated. */
    private static function rulesOf(array $result): array
    {
        $rules = array_values(array_unique(array_column($result['errors'], 'rule')));
        sort($rules);
        return $rules;
    }

    /**
     * `$n` filler cards, to bring a deck to the required 99.
     *
     * Padding with basic Plains: they are the only cards that may legally repeat,
     * they are on-colour for the mono-white test commander, and they are neither
     * banned nor non-common — so the padding itself can never raise a rule and
     * muddy what the test is asserting.
     */
    private static function filler(int $n): string
    {
        return $n > 0 ? "{$n} Plains\n" : '';
    }
}
