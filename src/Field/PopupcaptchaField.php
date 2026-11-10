<?php
namespace Joomla\Module\WedalJoomlaCallback\Site\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\RadioField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Module\WedalJoomlaCallback\Site\Helper\FormBuilderHelper;
use Joomla\Registry\Registry;

/*
Настройка «Использовать встроенную CAPTCHA Joomla» всплывающей формы (popup_powcaptcha).
Обычный переключатель «Да/Нет» с тремя отличиями:
	- где плагина PowCaptcha нет (Joomla 4, 5 и 6.0), поле не выводится;
	- если плагин установлен, но выключен, под переключателем — подсказка, как его включить;
	- у модуля, сохранённого до появления настройки, значение выводится из прежней
 */
class PopupcaptchaField extends RadioField
{
	protected $type = 'Popupcaptcha';

	/** @var bool|null Плагин установлен (включён или нет). */
	private $installed;

	public function setup(\SimpleXMLElement $element, $value, $group = null)
	{
		if (!parent::setup($element, $value, $group)) {
			return false;
		}

		$params = $this->form ? $this->form->getValue('params') : null;
		$params = new Registry(is_object($params) || is_array($params) ? $params : array());

		// Новый модуль получает значение по умолчанию («Нет»), сохранённый без настройки
		if ($this->form && (int) $this->form->getValue('id') > 0 && !$params->exists('popup_powcaptcha')) {
			$this->value = FormBuilderHelper::popupUsesPowCaptcha($params) ? '1' : '0';
		}

		return true;
	}

	public function renderField($options = array())
	{
		return $this->isInstalled() ? parent::renderField($options) : '';
	}

	protected function getInput()
	{
		$input = parent::getInput();

		if ($this->isInstalled() && !PluginHelper::isEnabled('captcha', FormBuilderHelper::POPUP_CAPTCHA_PLUGIN)) {
			$input .= '<div class="alert alert-warning mt-2 mb-0">'
				. Text::_('MOD_WEDAL_JOOMLA_CALLBACK_POPUP_POWCAPTCHA_DISABLED')
				. '</div>';
		}

		return $input;
	}

	/*
	Плагин установлен — включённый или выключенный. PluginHelper знает только о включённых.
	 */
	private function isInstalled()
	{
		if ($this->installed === null) {
			try {
				$db = Factory::getContainer()->get('DatabaseDriver');
				// createQuery() — с Joomla 5, getQuery(true) в Joomla 6 устарел.
				$query = (method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true))
					->select('COUNT(*)')
					->from($db->quoteName('#__extensions'))
					->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
					->where($db->quoteName('folder') . ' = ' . $db->quote('captcha'))
					->where($db->quoteName('element') . ' = ' . $db->quote(FormBuilderHelper::POPUP_CAPTCHA_PLUGIN));

				$this->installed = (int) $db->setQuery($query)->loadResult() > 0;
			} catch (\Throwable $exception) {
				$this->installed = false;
			}
		}

		return $this->installed;
	}
}
