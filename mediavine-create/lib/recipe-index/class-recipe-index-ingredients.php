<?php
namespace Mediavine\Create;

/**
 * Reads what an ingredient line is about: "2 cups light brown sugar, packed"
 * is brown sugar.
 *
 * Lines are written by hand, so this is a set of rules of thumb for English. In
 * other languages it still drops amounts and notes, but groups less. A name it
 * gets wrong only makes a poor suggestion: nothing else on the site uses it.
 */
class Recipe_Index_Ingredients {

	/** Longest name kept, in words. More than this is a sentence. */
	const MAX_WORDS = 5;

	/** Amounts, sizes and packs that come before the ingredient. */
	const UNITS = 'cup|cups|c|tablespoon|tablespoons|tbsp|tbsps|tbs|tbl|tbls|tblsp|tblspn|tblspns|teaspoon|teaspoons|tsp|tsps|t|ounce|ounces|oz|ozs|fl|fluid|pound|pounds|lb|lbs|g|gr|grs|gram|grams|gramme|grammes|gms|kg|kgs|kilo|kilos|kilogram|kilograms|mg|ml|mls|milliliter|milliliters|millilitre|millilitres|cl|dl|l|liter|liters|litre|litres|pint|pints|pt|quart|quarts|qt|gallon|gallons|gal|inch|inches|cm|mm|pinch|pinches|dash|dashes|splash|drizzle|drop|drops|handful|handfuls|bunch|bunches|sprig|sprigs|stalk|stalks|rib|ribs|head|heads|ear|ears|clove|cloves|bulb|bulbs|knob|piece|pieces|slice|slices|strip|strips|stick|sticks|can|cans|tin|tins|jar|jars|bottle|bottles|bag|bags|box|boxes|package|packages|packet|packets|pkg|pkgs|pack|packs|container|containers|carton|cartons|tub|tubs|tube|tubes|block|blocks|loaf|loaves|bar|bars|sheet|sheets|scoop|scoops|slab|slabs|square|squares|envelope|envelopes|batch|recipe|serving|servings|one|two|three|four|five|six|eight|ten|dozen|half|quarter|couple|few|several|a|an|x|of|about|approx|approximately|around|roughly|plus|more|heaping|heaped|scant|level|rounded|generous|good|each|additional|extra|to|at|least';

	/** Words about size, freshness or preparation. */
	const DESCRIPTIONS = 'large|medium|small|big|jumbo|mini|extra|xl|thick|thin|thinly|thickly|finely|roughly|coarsely|freshly|fresh|lightly|firmly|loosely|tightly|well|very|packed|chopped|minced|diced|sliced|grated|shredded|crushed|crumbled|mashed|peeled|unpeeled|cooked|uncooked|precooked|raw|softened|melted|chilled|cooled|lukewarm|boiling|toasted|roasted|unsalted|salted|unsweetened|organic|ripe|overripe|boneless|skinless|lean|dry|dried|frozen|thawed|canned|tinned|granulated|kosher|sea|table|himalayan|maldon|fine|coarse|flaky|flaked|pure|quality|favorite|favourite|your|my|the|some|any|optional|trimmed|rinsed|drained|beaten|whisked|separated|sifted|halved|quartered|cubed|pitted|seeded|deseeded|squeezed|torn|cut|shelled|hulled|cored|stemmed|washed|soft|plain|free|range|homemade|storebought|leftover|prepared|heirloom|baby|virgin|chunky|warm|cold|sharp|mild|aged|packaged|instant|active|flat|leaf|curly|count';

	/** Where the ingredient ends and a note begins. */
	const NOTES = 'for|plus|such|like|about|from|divided|optional|at|with|without|in|on|if|as|to|into|per|until|depending|preferably|i|we|you|not|but|room|adjust|more|cut|melted|softened|chopped|minced|diced|sliced|beaten|drained|rinsed|peeled|separated|packed|sifted|halved|cubed|see|note';

	/** Names that mean the same, once written as a key. The first word of each list is the one kept. */
	const SAME = [
		'sugar'            => 'white-sugar|cane-sugar|caster-sugar|castor-sugar|superfine-sugar|granulated-white-sugar',
		'brown-sugar'      => 'light-brown-sugar|dark-brown-sugar|light-muscovado-sugar|dark-muscovado-sugar|muscovado-sugar',
		'powdered-sugar'   => 'icing-sugar|confectioner-sugar|confectioners-sugar|confectioner-s-sugar|confectionary-sugar',
		'flour'            => 'all-purpose-flour|ap-flour|white-flour|purpose-flour',
		'self-rising-flour' => 'self-raising-flour',
		'baking-soda'      => 'bicarbonate-of-soda|bicarb|bicarb-soda|bicarb-of-soda|bicarbonate-soda',
		'cornstarch'       => 'corn-starch|cornflour',
		'vanilla'          => 'vanilla-extract|vanilla-essence|vanilla-bean-paste|vanilla-paste',
		'cocoa'            => 'cocoa-powder|cacao|cacao-powder',
		'heavy-cream'      => 'double-cream|whipping-cream|heavy-whipping-cream',
		'yogurt'           => 'yoghurt|natural-yogurt|natural-yoghurt',
		'greek-yogurt'     => 'greek-yoghurt',
		'olive-oil'        => 'extra-virgin-olive-oil|evoo',
		'black-pepper'     => 'pepper|ground-pepper|cracked-pepper|cracked-black-pepper|black-peppercorn',
		'red-pepper-flake' => 'red-pepper-flakes|red-pepper-crushed|chili-flake|chilli-flake|chile-flake|red-chili-flake|red-chilli-flake|chili-pepper-flake',
		'chili-powder'     => 'chilli-powder|chile-powder',
		'chili'            => 'chilli|chile|chily|chilly',
		'red-chili'        => 'red-chilli|red-chile',
		'green-chili'      => 'green-chilli|green-chile',
		'green-onion'      => 'scallion|spring-onion|salad-onion',
		'onion'            => 'red-onion|yellow-onion|white-onion|brown-onion|sweet-onion|vidalia-onion',
		'bell-pepper'      => 'red-bell-pepper|green-bell-pepper|yellow-bell-pepper|orange-bell-pepper|capsicum',
		'garlic'           => 'garlic-clove',
		'ginger'           => 'ginger-root|root-ginger',
		'celery'           => 'celery-stalk|celery-stick|celery-rib',
		'eggplant'         => 'aubergine|egg-plant',
		'zucchini'         => 'courgette',
		'arugula'          => 'rocket',
		'beet'             => 'beetroot',
		'chickpea'         => 'garbanzo-bean|garbanzo|chick-pea',
		'shrimp'           => 'prawn',
		'ground-beef'      => 'beef-mince|minced-beef',
		'ground-pork'      => 'pork-mince',
		'ground-lamb'      => 'lamb-mince',
		'parmesan'         => 'parmigiano-reggiano|parmigiano|parmesan-reggiano|parmesan-cheese|parmigiano-reggiano-cheese',
		'cream-cheese'     => 'philadelphia|philadelphia-cream-cheese',
		'tomato-paste'     => 'double-concentrated-tomato-paste|concentrated-tomato-paste',
		'oat'              => 'rolled-oat|old-fashioned-oat|quick-oat|quick-cooking-oat|porridge-oat|oatmeal',
		'soy-sauce'        => 'light-soy-sauce|dark-soy-sauce|soya-sauce|low-sodium-soy-sauce|reduced-sodium-soy-sauce',
	];

	/** Parts and shapes, dropped from the end: garlic cloves are garlic. */
	const PARTS = 'leaf|leaves|clove|cloves|floret|florets|sprig|sprigs|stalk|stalks|stick|sticks|head|heads|bulb|bulbs|kernel|kernels|wedge|wedges|slice|slices|chunk|chunks|cubes|pieces|halves';

	/** Leaves that are the ingredient. */
	const LEAVES = 'bay|curry|grape|banana|lime|kaffir|vine';

	/** Cheeses known by their first name, so "cheddar cheese" and "cheddar" are one. */
	const CHEESES = 'cheddar|parmesan|mozzarella|feta|gouda|gruyere|ricotta|mascarpone|brie|camembert|provolone|halloumi|pecorino|asiago|fontina|emmental|manchego|paneer|stilton';

	/** Meat and fish: thighs are chicken too, and so is anything else but NOT_MEAT. */
	const MEATS    = 'chicken|beef|pork|lamb|turkey|duck|veal|salmon|cod|tuna|bacon';
	const NOT_MEAT = 'stock|broth|bouillon|gravy|seasoning|soup|sauce|base|fat|cube|dripping|powder|rub|marinade|sausage|flavoring|flavouring';

	/** Last words that don't stand for the whole: coconut milk isn't milk. Everything else does: oyster mushrooms are mushrooms. */
	const DISTINCT = 'butter|milk|flour|sugar|cream|cheese|pepper|potato|onion|salt|sauce|powder|paste|puree|stock|broth|bouillon|extract|essence|chip|seed|flake|juice|zest|peel|water|bean|roll|leaf|syrup|soda|mix|seasoning|filling|topping|crumb|cracker|soup|starch|tartar|egg|cube|granule|dressing|stick|ball|chocolate|coffee|tea|root|heart|piece|fraiche|spray|coating|half|jelly|jam|cake|cookie|bar|paper|nut|corn|pea|grass|spice|fruit|skin|bone|fat|yolk|white|mince|cider|wrapper|sheet|curd|foam|color|coloring|colouring|breast|thigh|leg|wing|fillet|filet|loin|tenderloin|shoulder|steak|chop|drumstick|belly|cutlet|tender';

	/** In nearly every kitchen, so not worth suggesting first. */
	const STAPLES = [ 'water', 'salt', 'black-pepper', 'oil', 'olive-oil', 'vegetable-oil', 'sunflower-oil', 'canola-oil', 'sugar', 'flour', 'baking-powder', 'baking-soda', 'vanilla', 'cornstarch', 'hot-water', 'cooking-spray', 'ice', 'cinnamon', 'cumin', 'paprika', 'oregano', 'garlic-powder', 'onion-powder', 'thyme', 'yeast', 'bay-leaf' ];

	/**
	 * What a recipe's lines are about.
	 *
	 * @param string[] $lines Plain ingredient lines.
	 * @return array { names: string[] label by key, kinds: string[] keys those also count as }
	 */
	public static function read( array $lines ) {
		$names = [];
		$kinds = [];
		foreach ( $lines as $line ) {
			foreach ( self::phrases( (string) $line ) as $phrase ) {
				list( $key, $label ) = self::name( $phrase );
				if ( '' === $key ) {
					continue;
				}
				$names += [ $key => $label ];
				list( $also, $kind ) = self::family( $key );
				if ( $also ) {
					$names += [ $also => $also ];
				}
				if ( $kind ) {
					$kinds[ $kind ] = $kind;
				}
			}
		}

		return [
			'names' => $names,
			'kinds' => array_values( array_diff_key( $kinds, $names ) ),
		];
	}

	/**
	 * The key for what a reader typed: "Eggs" is egg.
	 *
	 * @param string $text Text.
	 * @return string '' when it names nothing.
	 */
	public static function key( $text ) {
		return (string) key( self::read( [ $text ] )['names'] );
	}

	/**
	 * The ingredients in a line, without amounts and notes. "Salt and pepper" holds two.
	 *
	 * @param string $line Ingredient line.
	 * @return string[]
	 */
	private static function phrases( $line ) {
		$text = html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES, 'UTF-8' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
		$text = str_replace( [ '’', '´', '®', '™', '*' ], [ "'", "'", '', '', '' ], $text );
		// "[pure vanilla](https://…)" is a link, "(15 oz)" a size.
		$text = preg_replace( [ '/\[([^\[\]]*)\](?:\([^()]*\))?/u', '/\([^()]*\)/u', '/[()\[\]].*$/u' ], [ '$1', ' ', '' ], $text );
		$text = preg_replace(
			[
				'/\b(?:crushed|dried) (red pepper|chil+[iey])s?(?: flakes?)?\b/u',
				// One thing, not two.
				'/\bhalf (?:and|&|n) half\b/u',
				'/\bsemi[ -]?sweet\b/u',
				'/\b(?:at )?room[ -]temp(?:erature)?\b/u',
				'/\ball[ -]purpose\b|\b(?:low|lower|reduced|full|non|no|fat|gluten|sugar)[ -](?:sodium|salt|fat|free|sugar)(?: added)?\b/u',
				'/^.*?\b(juice|zest|peel|rind)\b.*? of .*?\b(lemon|lime|orange)s?\b/u',
			],
			[ '$1 flakes', 'half-and-half', 'semisweet', ' ', ' ', '$2 $1' ],
			(string) $text
		);
		$text = self::without_amount( (string) $text );

		$text  = preg_split( '/[,;:|]|\s[–—-]\s|\.\s|\s(?:' . self::NOTES . ')(?=\s|$)/u', ' ' . $text, 2 );
		$parts = preg_split( '#\s+(?:and/or|or|and|&|\+)\s+|\s*/\s*#u', trim( (string) $text[0] ) );
		$parts = array_values( array_filter( array_map( [ __CLASS__, 'without_amount' ], is_array( $parts ) ? $parts : [] ), 'strlen' ) );

		// "vegetable or canola oil"
		$last = $parts ? strrchr( end( $parts ), ' ' ) : false;
		foreach ( $last ? $parts : [] as $index => $part ) {
			if ( preg_match( '/^(?:vegetable|canola|olive|sunflower|peanut|grapeseed|avocado|coconut|rapeseed|corn|chicken|beef|turkey|fish|almond|oat|soy|red|white|yellow|green|brown|black|rice|cider|light|dark|heavy|whole|skim)$/u', $part ) ) {
				$parts[ $index ] .= $last;
			}
		}

		// "chicken broth or stock"
		return count( $parts ) > 1 ? array_diff( $parts, [ 'stock', 'broth' ] ) : $parts;
	}

	/**
	 * @param string $text Lowercase text.
	 * @return string The text from the first word that isn't an amount, unit or size.
	 */
	private static function without_amount( $text ) {
		$words = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$words = $words ? $words : [];
		$unit  = '';
		while ( $words && preg_match( '#^[\d\p{No}.,/~x×+–—%⁄-]*(' . self::UNITS . '|' . self::DESCRIPTIONS . '|)[.,]?$#u', $words[0], $match ) ) {
			$unit = $match[1];
			array_shift( $words );
		}

		// The spice, when nothing follows it.
		return ! $words && 0 === strpos( $unit, 'clove' ) ? $unit : implode( ' ', $words );
	}

	/**
	 * @param string $phrase Ingredient without its amount.
	 * @return string[] { key, label }; '' for text that names nothing.
	 */
	private static function name( $phrase ) {
		$words  = [];
		$all    = preg_split( '/[\s-]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $all ? $all : [] as $index => $word ) {
			// Not trim(): it works on bytes, and cuts letters that share one with “ or ”.
			$word = (string) preg_replace( '/^[.\'"!?“”]+|[.\'"!?“”]+$/u', '', $word );
			$next = isset( $all[ $index + 1 ] ) ? $all[ $index + 1 ] : '';
			if ( '' === $word || preg_match( '/^(?:' . self::DESCRIPTIONS . ')$/u', $word ) ) {
				// "Flat-leaf parsley", but a bay leaf.
				if ( 'leaf' !== $word || ! $words ) {
					continue;
				}
			}
			if ( ( 'whole' === $word && ! preg_match( '/^(?:wheat|grain|meal)/u', $next ) )
				|| ( 'hot' === $word && 'water' === $next )
				|| ( 'ground' === $word && ! preg_match( '/^(?:' . self::MEATS . '|meat|bison|venison|sausage|chuck)/u', $next ) ) ) {
				continue;
			}
			$words[] = $word;
		}
		while ( count( $words ) > 1 && preg_match( '/^(?:' . self::PARTS . ')$/u', end( $words ) ) && ! preg_match( '/^(?:' . self::LEAVES . ')$/u', $words[0] ) ) {
			array_pop( $words );
		}
		if ( ! $words || count( $words ) > self::MAX_WORDS || ! preg_match( '/^\p{L}/u', $words[0] ) ) {
			return [ '', '' ];
		}

		$last = count( $words ) - 1;
		if ( $last && preg_match( '/^cheeses?$/u', $words[ $last ] ) && preg_match( '/^(?:' . self::CHEESES . ')$/u', $words[ $last - 1 ] ) ) {
			array_pop( $words );
			--$last;
		}
		$label          = implode( ' ', $words );
		$words[ $last ] = self::singular( $words[ $last ] );
		$key            = sanitize_title( implode( ' ', $words ) );
		if ( strlen( $key ) < 2 || strlen( $key ) > 180 ) {
			return [ '', '' ];
		}

		return [ isset( self::same()[ $key ] ) ? self::same()[ $key ] : $key, $label ];
	}

	/**
	 * What else a reader could call an ingredient.
	 *
	 * @param string $key Ingredient key.
	 * @return string[] { a name worth suggesting itself, a name only worth matching }; '' for none.
	 */
	private static function family( $key ) {
		$words = explode( '-', $key );
		$last  = end( $words );
		if ( count( $words ) < 2 ) {
			return [ '', preg_match( '/^(?:' . self::CHEESES . ')$/', $key ) ? 'cheese' : '' ];
		}
		if ( ! preg_match( '/^(?:' . self::NOT_MEAT . ')$/', $last ) && preg_match( '/(?:^|-)(' . self::MEATS . ')(?:-|$)/', $key, $match ) ) {
			return [ $match[1], '' ];
		}
		if ( preg_match( '/^(lemon|lime|orange)-(?:juice|zest|peel|rind|slice|wedge)$|^(egg)-(?:yolk|white|wash)$/', $key, $match ) ) {
			return [ end( $match ), '' ];
		}
		if ( preg_match( '/^(?:' . self::CHEESES . ')$/', $last ) ) {
			return [ '', $last ];
		}
		return [ '', preg_match( '/^(?:' . self::DISTINCT . ')$/', $last ) || ! preg_match( '/^[a-z]{3,}$/', $last ) ? '' : $last ];
	}

	/**
	 * @param string $word Lowercase word.
	 * @return string
	 */
	private static function singular( $word ) {
		if ( strlen( $word ) < 4 || 's' !== substr( $word, -1 ) || preg_match( '/(?:ss|us|is|molasses|swiss|hummus|couscous)$/', $word ) ) {
			return $word;
		}
		$rules = [
			'/^(cookie|brownie|smoothie|pie|veggie|cooky)s$/' => '$1',
			'/^(lea|loa|hal|kni)ves$/' => '$1f',
			'/ies$/'                   => 'y',
			'/(ch|sh|ss|x|o)es$/'      => '$1',
			'/s$/'                     => '',
		];
		foreach ( $rules as $pattern => $replacement ) {
			if ( preg_match( $pattern, $word ) ) {
				return (string) preg_replace( $pattern, $replacement, $word );
			}
		}
		return $word;
	}

	/**
	 * Other names for an ingredient, so typing "scallion" finds green onions.
	 *
	 * @param string $key Ingredient key.
	 * @return string Words.
	 */
	public static function other_names( $key ) {
		return isset( self::SAME[ $key ] ) ? str_replace( [ '-', '|' ], ' ', self::SAME[ $key ] ) : '';
	}

	/**
	 * @return array<string,string> The key kept, by each other way to say it.
	 */
	private static function same() {
		static $same = null;
		if ( null === $same ) {
			$same = [];
			foreach ( self::SAME as $key => $others ) {
				$same += array_fill_keys( explode( '|', $others ), $key );
			}
		}
		return $same;
	}
}
