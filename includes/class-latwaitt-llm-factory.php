<?php
/**
 * Resolves which translation engine a job goes to, and which one it comes back
 * from.
 *
 * Two questions that look the same and are not:
 *
 *   create()        "what should translate this?"  — always has an answer, and
 *                                                    falls back to the default.
 *   create_known()  "what sent THIS row?"          — may answer nothing, and a
 *                                                    wrong answer is worse than
 *                                                    none.
 *
 * The second matters because a row in flight carries the provider it was
 * dispatched with, in the queue's `provider` column. Polling an open job
 * against another vendor's API burns the retry budget and parks work that was
 * already paid for as failed. So create_known() deliberately does not consult
 * get_providers(): that list is what a site may *select*, and an add-on is free
 * to narrow it — by licence state, for instance — long after a row went out.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_LLM_Factory {

    const PROVIDER_OPENAI = 'openai';
    const PROVIDER_GEMINI = 'gemini';
    const PROVIDER_GOOGLE_MT = 'google_translate';
    const PROVIDER_MYMEMORY = 'mymemory';

    /**
     * LATW Cloud (LATWAITT_Cloud::PROVIDER). Declared here as well so this
     * class never needs the cloud classes loaded to name it — uninstall.php
     * and early add-on calls reach it before load_dependencies().
     */
    const PROVIDER_CLOUD = 'latw-cloud';

    const DEFAULT_PROVIDER = self::PROVIDER_OPENAI;

    /**
     * The option holding the site's chosen engine.
     */
    const OPTION_PROVIDER = 'latwaitt_llm_provider';

    /** The option holding the site's chosen processing mode. */
    const OPTION_PROCESSING_MODE = 'latwaitt_processing_mode';

    /**
     * Selectable engines, id => label.
     *
     * @return array<string,string>
     */
    public static function get_providers() {
        $providers = array(
            // Translates on LATW's servers instead of this one (LATWAITT_Cloud_Engine).
            self::PROVIDER_CLOUD => 'LATW Cloud',
            self::PROVIDER_OPENAI => 'OpenAI',
            self::PROVIDER_GEMINI => 'Google Gemini',
            self::PROVIDER_GOOGLE_MT => 'Google Translate',
            self::PROVIDER_MYMEMORY => 'MyMemory (free)',
        );

        /**
         * Selectable translation engines, as id => label.
         *
         * Anything added here must also answer `latwaitt_create_provider` for
         * that id, and add its models to `latwaitt_models` and its
         * prices to `latwaitt_model_pricing`.
         *
         * @param array<string,string> $providers
         */
        $providers = apply_filters('latwaitt_providers', $providers);

        return is_array($providers) && $providers ? $providers : array(self::PROVIDER_OPENAI => 'OpenAI');
    }

    /**
     * Engines that are plain machine translation rather than language models.
     *
     * They take strings instead of prompts, so the prompt template, the website
     * description and the reasoning effort do not apply to them — and the
     * settings screen says so rather than showing fields that do nothing.
     *
     * @return string[]
     */
    public static function get_mt_providers() {
        /**
         * Which engines are plain machine-translation engines.
         *
         * @param string[] $mt_providers
         */
        return (array) apply_filters('latwaitt_mt_providers', array(self::PROVIDER_GOOGLE_MT, self::PROVIDER_MYMEMORY));
    }

    /**
     * @param string|null $provider
     * @return bool
     */
    public static function is_mt_provider($provider = null) {
        if ($provider === null) {
            $provider = self::get_active_provider();
        }

        return in_array($provider, self::get_mt_providers(), true);
    }

    /**
     * The engine the site is configured to use.
     *
     * @return string
     */
    public static function get_active_provider() {
        if (class_exists('LATWAITT_Cloud_Connection') && LATWAITT_Cloud_Connection::is_connected()) {
            return self::PROVIDER_CLOUD;
        }

        $provider = (string) get_option(self::OPTION_PROVIDER, self::DEFAULT_PROVIDER);

        return isset(self::get_providers()[$provider]) ? $provider : self::DEFAULT_PROVIDER;
    }

    /**
     * Label of the active engine, for user-facing messages.
     *
     * @return string
     */
    public static function get_active_provider_label() {
        $providers = self::get_providers();
        $active    = self::get_active_provider();

        return isset($providers[$active]) ? $providers[$active] : $active;
    }

    /**
     * The engine to translate with.
     *
     * @param string|null $provider Engine id, or null for the configured one.
     * @return LATWAITT_LLM_Provider
     */
    public static function create($provider = null) {
        if ($provider === null) {
            $provider = self::get_active_provider();
        }

        $instance = self::create_known($provider);

        // An id nobody claims falls back to the default engine, which is what
        // every caller working from the *configured* engine expects.
        return $instance instanceof LATWAITT_LLM_Provider ? $instance : new LATWAITT_LLM_API();
    }

    /**
     * The engine for a specific id, or null when nothing claims it.
     *
     * @param string $provider
     * @return LATWAITT_LLM_Provider|null
     */
    public static function create_known($provider) {
        if (!is_string($provider) || $provider === '') {
            return null;
        }

        /**
         * Build an engine instance for an id the core does not know.
         *
         * Return a LATWAITT_LLM_Provider to claim the id, or null to let the
         * core handle it.
         *
         * @param LATWAITT_LLM_Provider|null $instance
         * @param string                     $provider
         */
        $instance = apply_filters('latwaitt_create_provider', null, $provider);

        if ($instance instanceof LATWAITT_LLM_Provider) {
            return $instance;
        }

        // class_exists() rather than a bare `new`: this is reachable before
        // load_dependencies() has run — from uninstall.php, or from an add-on
        // that asks too early — and a missing class there would be a fatal
        // instead of the "nothing claims this id" answer callers expect.
        $known = array(
            self::PROVIDER_CLOUD => 'LATWAITT_Cloud_Engine',
            self::PROVIDER_OPENAI => 'LATWAITT_LLM_API',
            self::PROVIDER_GEMINI => 'LATWAITT_LLM_Gemini',
            self::PROVIDER_GOOGLE_MT => 'LATWAITT_MT_Google',
            self::PROVIDER_MYMEMORY => 'LATWAITT_MT_MyMemory',
        );

        if (isset($known[$provider]) && class_exists($known[$provider])) {
            return new $known[$provider]();
        }

        return null;
    }

    /**
     * How a job for this engine should be sent.
     *
     * The site's own pick, unless the active engine cannot serve it — a site
     * that chose Background and then switched to an engine without it keeps
     * translating on the cheapest thing that engine actually has, rather than
     * stopping.
     *
     * @param LATWAITT_LLM_Provider $provider
     * @return string One of LATWAITT_LLM_Provider::MODE_*.
     */
    public static function get_dispatch_mode(LATWAITT_LLM_Provider $provider) {
        $mode = self::get_processing_mode();

        /**
         * The dispatch mode for a job.
         *
         * Returning a mode the engine does not support is ignored — the queue
         * would have nothing to call.
         *
         * @param string                $mode
         * @param LATWAITT_LLM_Provider $provider
         */
        $mode = (string) apply_filters('latwaitt_dispatch_mode', $mode, $provider);

        // A mode the engine cannot serve is downgraded rather than refused: a
        // site that picked Background or Batch and then switched to an engine
        // without it should keep translating, not stop.
        if (!$provider->supports_mode($mode)) {
            $mode = $provider->supports_mode(LATWAITT_LLM_Provider::MODE_BACKGROUND)
                ? LATWAITT_LLM_Provider::MODE_BACKGROUND
                : LATWAITT_LLM_Provider::MODE_SYNC;
        }

        return $provider->supports_mode($mode) ? $mode : LATWAITT_LLM_Provider::MODE_SYNC;
    }

    /**
     * The processing mode the site asked for, before the engine gets a say.
     *
     * @return string One of LATWAITT_LLM_Provider::MODE_*.
     */
    public static function get_processing_mode() {
        $mode = (string) get_option(self::OPTION_PROCESSING_MODE, LATWAITT_LLM_Provider::MODE_BACKGROUND);

        return isset(self::get_processing_modes()[$mode]) ? $mode : LATWAITT_LLM_Provider::MODE_BACKGROUND;
    }

    /**
     * The processing modes a site may pick, id => label.
     *
     * Every one of them is something a real engine can actually run — there is
     * no "Automatic" entry, because that was never a fourth way of sending a
     * job, only a description of what the engine falls back to on its own. The
     * settings screen additionally hides, per engine, whichever of these its
     * active engine cannot serve (see LATWAITT_LLM_Provider::supported_modes()).
     *
     * @return array<string,string>
     */
    public static function get_processing_modes() {
        return array(
            LATWAITT_LLM_Provider::MODE_SYNC       => __('Synchronous (wait for result)', 'latw-ai-translation-for-translatepress'),
            LATWAITT_LLM_Provider::MODE_BATCH      => __('Batch (cheaper, delayed)', 'latw-ai-translation-for-translatepress'),
            LATWAITT_LLM_Provider::MODE_BACKGROUND => __('Background (OpenAI only)', 'latw-ai-translation-for-translatepress'),
        );
    }

    /**
     * Whether the active engine has an API key configured.
     *
     * @return bool
     */
    public static function has_api_key() {
        $engine = self::create();
        $fields = $engine->get_provider_fields();

        // An engine that works without a key — MyMemory — is ready as it is.
        if (isset($fields['needs_key']) && !$fields['needs_key']) {
            return true;
        }

        return $engine->has_api_key();
    }

    /**
     * The message shown when the active engine is missing its key.
     *
     * Asked of the engine, because not every engine has a key: LATW Cloud is
     * not connected rather than missing one.
     *
     * @return string
     */
    public static function missing_api_key_message() {
        return self::create()->missing_key_message();
    }
}
