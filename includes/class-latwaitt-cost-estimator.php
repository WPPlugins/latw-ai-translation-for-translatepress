<?php
/**
 * Cost Estimator for LATWAITT
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cost_Estimator {

    /**
     * Prices per 1K tokens, for every model the plugin knows about.
     *
     * Deliberately wider than the free model catalogue: a site that used a
     * Pro model must still cost its history correctly after the add-on is
     * switched off.
     */
    const PRICING = array(
        'gpt-6-luna' => array(
            'input' => 0.0001,
            'output' => 0.0005,
        ),
        // OpenAI models the Pro add-on offers. Priced here as well, so their
        // history keeps its cost when the add-on is deactivated.
        'gpt-6.2-astra' => array(
            'input' => 0.008,
            'output' => 0.04,
        ),
        'gpt-6.2-sol' => array(
            'input' => 0.002,
            'output' => 0.01,
        ),
        'gpt-6.1-terra' => array(
            'input' => 0.001,
            'output' => 0.005,
        ),
        // Legacy: no longer selectable, kept so past translations in History stay priced correctly
        'gpt-6.1-sol' => array(
            'input' => 0.002,
            'output' => 0.01,
        ),
        'gpt-6-sol' => array(
            'input' => 0.002,
            'output' => 0.01,
        ),
        'gpt-6-astra' => array(
            'input' => 0.01,
            'output' => 0.05,
        ),
        'gpt-5.5' => array(
            'input' => 0.005,
            'output' => 0.03,
        ),
        'gpt-5.4-mini' => array(
            'input' => 0.00075,
            'output' => 0.0045,
        ),
        'gpt-5.4-nano' => array(
            'input' => 0.0002,
            'output' => 0.00125,
        ),
        'gpt-5.6-luna' => array(
            'input' => 0.0002,
            'output' => 0.0012,
        ),
        // Gemini. Priced per 1K tokens like the rest of the table, so the
        // history screen can total a site that switched engines mid-project.
        // Google's standard paid tier: $0.30 in / $2.50 out per million.
        'gemini-3.5-flash-lite' => array(
            'input' => 0.0003,
            'output' => 0.0025,
        ),
        // Machine translation is billed per character, not per token. These
        // engines report billed characters in the input column and nothing in
        // the output one, so the rate is "per 1K characters" and output is 0.
        // Google Cloud Translation: $20 per million characters.
        'google-translate-nmt' => array(
            'input' => 0.02,
            'output' => 0,
        ),
        'google-translate-base' => array(
            'input' => 0.02,
            'output' => 0,
        ),
        // Free within a daily quota, so the honest price is zero. The billed
        // character count is still recorded, so History shows the volume even
        // when the cost column reads 0.00.
        'mymemory-free' => array(
            'input' => 0,
            'output' => 0,
        ),
    );

    /**
     * Default model
     */
    const DEFAULT_MODEL = 'gpt-6-luna';

    /**
     * Price table, slug => [ input, output ] per 1K tokens.
     *
     * @return array<string,array<string,float>>
     */
    public static function get_pricing() {
        /**
         * Per-model token prices.
         *
         * The Pro add-on adds prices for any model it adds to the catalogue,
         * and either side may correct a price when OpenAI changes one.
         *
         * @param array<string,array<string,float>> $pricing
         */
        $pricing = apply_filters('latwaitt_model_pricing', self::PRICING);

        return is_array($pricing) ? $pricing : self::PRICING;
    }

    /**
     * Cost for translation
     */
    public static function calculate_translation_cost($input_tokens, $output_tokens, $model = null) {
        if ($model === null) {
            $model = self::DEFAULT_MODEL;
        }

        $pricing = self::get_pricing();

        if (!isset($pricing[$model])) {
            $model = self::DEFAULT_MODEL;
        }

        if (!isset($pricing[$model])) {
            return array(
                'input_cost'  => 0.0,
                'output_cost' => 0.0,
                'total_cost'  => 0.0,
            );
        }

        $input_cost = ($input_tokens / 1000) * $pricing[$model]['input'];
        $output_cost = ($output_tokens / 1000) * $pricing[$model]['output'];

        $total_cost = $input_cost + $output_cost;

        return array(
            'input_cost' => $input_cost,
            'output_cost' => $output_cost,
            'total_cost' => $total_cost,
        );
    }

}
