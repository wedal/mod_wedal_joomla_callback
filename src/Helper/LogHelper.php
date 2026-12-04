<?php
namespace Joomla\Module\WedalJoomlaCallback\Site\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Log\Log;

/**
 * Журнал модуля — logs/mod_wedal_joomla_callback.php.
 */
final class LogHelper
{
	// Категория и файл журнала модуля.
	private const CATEGORY = 'mod_wedal_joomla_callback';
	private const FILE = 'mod_wedal_joomla_callback.php';

	// Предел длины чужого текста в записи журнала.
	private const REASON_LIMIT = 500;

	/**
	 * Пишет запись в журнал модуля.
	 *
	 * @param   string  $message   Текст записи. Значения от посетителя попадают в него только проверенными:
	 *                             переводом строки можно разорвать запись и подделать следующую.
	 * @param   int     $priority  Уровень записи — константа Log.
	 *
	 * @return  void
	 */
	public static function add($message, $priority = Log::WARNING)
	{
		try {
			Log::addLogger(array('text_file' => self::FILE), Log::ALL, array(self::CATEGORY));
			Log::add($message, $priority, self::CATEGORY);
		} catch (\Throwable $exception) {
			// Потерянная запись журнала лучше прерванной заявки.
		}
	}

	/**
	 * Пишет в журнал исключение, прервавшее этап отправки заявки.
	 *
	 * @param   string      $stage      Этап отправки, на котором оно возникло.
	 * @param   \Throwable  $exception  Исключение.
	 *
	 * @return  void
	 */
	public static function addException($stage, \Throwable $exception)
	{
		self::add(sprintf(
			'The submission stage "%s" failed: %s in %s:%d: %s',
			$stage,
			get_class($exception),
			basename($exception->getFile()),
			$exception->getLine(),
			self::clean($exception->getMessage())
		), Log::ERROR);
	}

	/**
	 * Готовит для журнала чужой текст ошибки: без адресов, переводов строк и лишней длины.
	 *
	 * @param   string  $text  Текст исключения или ответа внешнего сервиса.
	 *
	 * @return  string
	 */
	public static function clean($text)
	{
		// Почтовик называет в тексте ошибки адреса получателей и посетителя.
		$text = preg_replace('/\S*@\S*/', '[email]', (string) $text);
		$text = trim(preg_replace('/[\x00-\x20\x7F]+/', ' ', $text));

		return mb_strimwidth($text, 0, self::REASON_LIMIT, '...', 'UTF-8');
	}
}
