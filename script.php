<?php
/**
 * @package   Astroid Framework
 * @author    Astroid Framework https://astroidframe.work
 * @copyright Copyright (C) 2009 - 2019 Astroid Framework.
 * @license   GNU/GPLv2 and later
 */
use Joomla\CMS\Factory;
// no direct access
defined('_JEXEC') or die;

class astroid_threeInstallerScript {

	/** @var TzTemplateRequirements|null */
	protected $requirements;

	/**
	 *
	 * Function to run before installing the template.
	 * What the template needs is listed in requirements.json. Astroid Framework is downloaded in its latest
	 * release when it is missing or too old. An Astroid that is new enough is not touched.
	 *
	 * @return bool  False stops the installation.
	 */
	public function preflight($type, $parent) {
		if ($type === 'uninstall') {
			return true;
		}

		require_once __DIR__ . '/requirements.php';

		$this->requirements = TzTemplateRequirements::fromFile(__DIR__ . '/requirements.json');
		$open               = $this->requirements->resolve();

		if ($open) {
			Factory::getApplication()->enqueueMessage($this->requirements->refusal($open), 'error');

			return false;
		}

		return true;
	}

	/**
	 *
	 * Function to run when installing the component
	 * @return void
	 */
	public function install($parent) {
	}

	/**
	 *
	 * Function to run when un-installing the component
	 * @return void
	 */
	public function uninstall($parent) {

	}

	/**
	 *
	 * Function to run when updating the component
	 * @return void
	 */
	function update($parent) {

	}

	/**
	 *
	 * Function to update database schema
	 */
	public function updateDatabaseSchema($update) {

	}

	/**
	 *
	 * Function to run after installing the component
	 */
	public function postflight($type, $parent) {
		if ($type !== 'uninstall' && $this->requirements) {
			echo $this->requirements->report();
		}
	}

}