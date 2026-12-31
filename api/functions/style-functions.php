<?php

/**
 * Light, dark, or following the device: the site's Style (Settings > Customize > Appearance > Colors & Themes) and the
 * visitor's own choice, which their browser keeps in a cookie so the first paint already has the right colours.
 */
trait StyleFunctions
{
	/** The style for this visitor: light, dark, auto (follows the device), or the site's own older value */
	public function styleMode()
	{
		return $this->styleChoice() ?? (string)($this->config['style'] ?? 'dark');
	}

	/** What the visitor chose in the user menu, or null. The cookie can hold anything, so only known values count */
	public function styleChoice()
	{
		$choice = $_COOKIE['londerland_style'] ?? null;
		return !empty($this->config['styleUserChoice']) && in_array($choice, ['light', 'dark', 'auto'], true) ? $choice : null;
	}

	/** The theme for light or dark: the site's theme when it is made for that style, else the one chosen for it */
	private function themeForStyle($style)
	{
		$site = $this->validateTheme($this->config['theme']);
		// a theme without a style (made by the admin) belongs to the site's own style
		if ($site && ($site['style'] ?? $this->config['style']) === $style) {
			return $this->config['theme'];
		}
		$theme = $this->config[$style === 'light' ? 'themeLight' : 'themeDark'] ?? '';
		return $this->validateTheme($theme) ? $theme : ($style === 'light' ? 'Blue' : 'Londerland');
	}

	/** Without a choice of the visitor, and with a fixed site style, everything is as the admin set it */
	private function themeForMode($mode)
	{
		return $this->styleChoice() === null || $mode === $this->config['style'] ? $this->config['theme'] : $this->themeForStyle($mode);
	}

	private function styleLink($id, $style, $media = '')
	{
		return '<link id="' . $id . '" href="css/' . ($style === 'light' ? 'light' : 'dark') . '.min.css?v=' . $this->fileHash . '" rel="stylesheet"' . $media . '>';
	}

	// Which of the two stylesheets counts is up to the browser, also when the device changes while the page is open
	private const STYLE_MEDIA = ['dark' => ' media="(prefers-color-scheme: dark)"', 'light' => ' media="not all and (prefers-color-scheme: dark)"'];

	/** The <link> with light.css or dark.css, or both when the device decides */
	public function styleTags()
	{
		$mode = $this->styleMode();
		if ($mode !== 'auto') {
			return $this->styleLink('style', $mode);
		}
		return $this->styleLink('style', 'dark', self::STYLE_MEDIA['dark']) . "\n    " . $this->styleLink('style-light', 'light', self::STYLE_MEDIA['light']);
	}

	/** The <link> with the theme, or both themes when the device decides */
	public function themeTags()
	{
		$mode = $this->styleMode();
		if ($mode !== 'auto') {
			return $this->setTheme($this->themeForMode($mode));
		}
		$dark = str_replace('>', self::STYLE_MEDIA['dark'] . '>', $this->setTheme($this->themeForStyle('dark')));
		$light = str_replace(['id="theme"', '>'], ['id="theme-light"', self::STYLE_MEDIA['light'] . '>'], $this->setTheme($this->themeForStyle('light')));
		return $dark . "\n" . $light;
	}

	/** For the switch in the user menu (applyStyle() in functions.js) */
	public function styleSettings()
	{
		$path = function ($theme) {
			$information = $this->validateTheme($theme);
			return $information ? $information['path'] . '/' . $information['name'] : 'css/themes/Londerland';
		};
		return [
			'choice' => $this->styleChoice(),
			'canChoose' => !empty($this->config['styleUserChoice']),
			'site' => (string)($this->config['style'] ?? 'dark'),
			'siteTheme' => $path($this->config['theme']),
			'light' => $path($this->themeForStyle('light')),
			'dark' => $path($this->themeForStyle('dark')),
		];
	}

	/** Themes made for one style (and the admin's own themes, which do not say) for the settings */
	private function themesForStyle($style)
	{
		$information = $this->getAllThemesInformation();
		return array_values(array_filter($this->getAllThemes(), function ($theme) use ($information, $style) {
			return ($information[$theme['value']]['style'] ?? $style) === $style;
		}));
	}
}
