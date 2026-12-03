<?php
namespace Joomla\Module\WedalJoomlaCallback\Site\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Filesystem\File;

/**
 * Уведомление о заявке в Telegram: текст заявки и вложения через Bot API.
 */
final class TelegramHelper
{
	// Пределы ожидания запросов, секунды: соединение, текст заявки, загрузка вложений.
	private const CONNECT_TIMEOUT = 5;
	private const TIMEOUT = 10;
	private const UPLOAD_TIMEOUT = 30;

	// Больше элементов в одной группе sendMediaGroup не принимает.
	private const MEDIA_GROUP_LIMIT = 10;

	// Предел Telegram для одного сообщения — в знаках UTF-16 — и предел числа сообщений на одну заявку.
	private const MESSAGE_LENGTH = 4096;
	private const MESSAGE_LIMIT = 10;

	private const PHOTO_TYPES = array('image/jpeg', 'image/png', 'image/webp');

	/** @var WedalJoomlaCallbackHelper Форма с параметрами модуля, полями и значениями. */
	private $form;

	/** @var bool Последний запрос не дождался ответа Telegram. */
	private $unreachable = false;

	/**
	 * Создаёт помощник уведомлений в Telegram.
	 *
	 * @param   WedalJoomlaCallbackHelper  $form  Форма с параметрами модуля, полями и значениями.
	 */
	public function __construct($form)
	{
		$this->form = $form;
	}

	/**
	 * Отправляет уведомление и вложения в Telegram.
	 *
	 * @param   array        $attached_files  Принятые вложения из AttachmentHelper.
	 * @param   string|null  $page_url        Проверенный адрес страницы отправки.
	 *
	 * @return  bool  false — текст заявки или вложения доставлены не полностью, причина записана в журнал.
	 */
	public function send($attached_files, $page_url = null)
	{
		$params = $this->form->params;

		if (!$params->get('telegram_api_key') || !$params->get('telegram_chat_id')) {
			LogHelper::add('The Telegram notification was not delivered: the API key or the chat ID is not set.');

			return false;
		}

		$delivered = $this->sendText($this->buildMessage($page_url));

		// Вложения ждали бы соединения впустую, а посетитель — ответа.
		if ($this->unreachable) {
			return false;
		}

		foreach ($this->buildMediaBatches($attached_files) as $batch) {
			if (!$this->sendMediaBatch($batch)) {
				$delivered = false;
			}
		}

		return $delivered;
	}

	/**
	 * Отправляет текст заявки; длинный — несколькими сообщениями.
	 *
	 * @param   string  $text  Текст заявки.
	 *
	 * @return  bool  Текст доставлен целиком.
	 */
	private function sendText($text)
	{
		$parts = $this->splitText($text);

		foreach (array_slice($parts, 0, self::MESSAGE_LIMIT) as $part) {
			$query = array('chat_id' => $this->form->params->get('telegram_chat_id'), 'text' => $part);

			if (!$this->request('sendMessage', http_build_query($query), self::TIMEOUT)) {
				return false;
			}
		}

		if (count($parts) > self::MESSAGE_LIMIT) {
			LogHelper::add('The Telegram notification was cut: the text is too long.');

			return false;
		}

		return true;
	}

	/**
	 * Делит текст на сообщения допустимой длины: по переводу строки, иначе по пробелу, иначе посреди слова.
	 *
	 * @param   string  $text  Текст заявки.
	 *
	 * @return  string[]  Не больше MESSAGE_LIMIT + 1 частей: лишняя означает, что текст не поместился.
	 */
	private function splitText($text)
	{
		$text = trim(mb_scrub($text, 'UTF-8'));
		$parts = array();

		while ($text !== '' && count($parts) <= self::MESSAGE_LIMIT) {
			$part = mb_convert_encoding(mb_substr($text, 0, self::MESSAGE_LENGTH, 'UTF-8'), 'UTF-16LE', 'UTF-8');
			$part = mb_convert_encoding(mb_strcut($part, 0, self::MESSAGE_LENGTH * 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE');

			if ($part !== $text) {
				foreach (array("\n", ' ') as $separator) {
					$position = strrpos($part, $separator);

					// Ближе к началу не режем: получилось бы сообщение из пары слов.
					if ($position > strlen($part) / 2) {
						$part = substr($part, 0, $position);
						break;
					}
				}
			}

			$parts[] = $part;
			$text = ltrim(substr($text, strlen($part)));
		}

		return $parts;
	}

	/**
	 * Раскладывает вложения по запросам Telegram.
	 *
	 * @param   array  $attached_files  Принятые вложения из AttachmentHelper.
	 *
	 * @return  array[]  Пачки вида ['type' => 'photo'|'document', 'files' => [...]].
	 */
	private function buildMediaBatches($attached_files)
	{
		$groups = array('photo' => array(), 'document' => array());

		foreach ($attached_files as $file) {
			$groups[$this->getMediaType($this->getAttachmentMimeType($file))][] = $file;
		}

		$batches = array();

		foreach ($groups as $type => $files) {
			foreach (array_chunk($files, self::MEDIA_GROUP_LIMIT) as $chunk) {
				$batches[] = array('type' => $type, 'files' => $chunk);
			}
		}

		return $batches;
	}

	/**
	 * Тип содержимого определяет finfo при приёме файла.
	 *
	 * @param   array  $file  Принятое вложение из AttachmentHelper.
	 *
	 * @return  string  Тип содержимого либо application/octet-stream, если он неизвестен.
	 */
	private function getAttachmentMimeType($file)
	{
		return isset($file['mime_type']) && is_string($file['mime_type']) && $file['mime_type'] !== ''
			? $file['mime_type']
			: 'application/octet-stream';
	}

	/**
	 * Фотографией уходит только то, что Telegram точно принимает как изображение. Остальное — документом: так владелец сайта получает файл в исходном виде, а не ошибку доставки.
	 *
	 * @param   string  $mimeType  Тип содержимого вложения.
	 *
	 * @return  string  photo или document.
	 */
	private function getMediaType($mimeType)
	{
		return in_array(strtolower((string) $mimeType), self::PHOTO_TYPES, true) ? 'photo' : 'document';
	}

	/**
	 * Отправляет одну пачку вложений.
	 *
	 * @param   array  $batch  Пачка из buildMediaBatches().
	 *
	 * @return  bool  Пачка принята Bot API.
	 */
	private function sendMediaBatch($batch)
	{
		$query = array('chat_id' => $this->form->params->get('telegram_chat_id'));
		$media = array();

		foreach ($batch['files'] as $file) {
			$filename = $file['stored_name'];

			$query[$filename] = new \CURLFile($file['path'], $this->getAttachmentMimeType($file), File::makeSafe($file['name']));
			$media[] = array('type' => $batch['type'], 'media' => 'attach://' . $filename);
			//@todo: добавить caption для изображений из label полей
		}

		if (count($media) === 1) {
			// sendMediaGroup требует не меньше двух элементов, поэтому одиночное вложение уходит своим методом и отдельным полем файла.
			$filename = $batch['files'][0]['stored_name'];
			$method = $batch['type'] === 'photo' ? 'sendPhoto' : 'sendDocument';
			$query[$batch['type']] = $query[$filename];
			unset($query[$filename]);
		} else {
			$method = 'sendMediaGroup';
			$query['media'] = json_encode($media);
		}

		return $this->request($method, $query, self::UPLOAD_TIMEOUT);
	}

	/**
	 * Выполняет запрос к Bot API.
	 *
	 * @param   string        $method   Метод Bot API.
	 * @param   string|array  $fields   Тело запроса: строка запроса либо массив с CURLFile.
	 * @param   int           $timeout  Предел ожидания ответа, секунды.
	 *
	 * @return  bool  Ответ получен, и Bot API сообщил об успехе.
	 */
	private function request($method, $fields, $timeout)
	{
		$ch = curl_init('https://api.telegram.org/bot' . $this->form->params->get('telegram_api_key') . '/' . $method);

		if ($ch === false) {
			$this->unreachable = true;
			LogHelper::add('The Telegram notification was not delivered: cURL could not be initialised.');

			return false;
		}

		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_HEADER, false);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);

		$result = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = $result === false ? curl_error($ch) : '';
		unset($ch);

		$this->unreachable = $result === false;

		if ($this->isSuccessfulResponse($result, $httpCode)) {
			return true;
		}

		$payload = json_decode((string) $result);

		LogHelper::add(sprintf(
			'The Telegram notification was not delivered: %s, HTTP %d: %s',
			$method,
			$httpCode,
			LogHelper::clean($payload->description ?? $error)
		));

		return false;
	}

	/**
	 * Собирает текст уведомления. Уходит без parse_mode, поэтому разметка в значениях остаётся обычным текстом.
	 *
	 * @param   string|null  $page_url  Проверенный адрес страницы отправки.
	 *
	 * @return  string
	 */
	private function buildMessage($page_url = null)
	{
		$tg_message = '';

		if ($this->form->params->get('telegram_introtext')) {
			$tg_message .= $this->form->params->get('telegram_introtext') . "\n\n";
		}

		foreach ($this->form->values as $key => $value) {
			if (is_array($value)) {
				$value = implode(', ', $value);
			}

			$tg_message .= $this->form->form->getFieldAttribute($key, 'label') . ': ' . $value . "\n";
		}

		if (!empty($page_url)) {
			$tg_message .= "\n" . Text::_('MOD_WEDAL_JOOMLA_CALLBACK_SEND_FROM_URL') . "\n" . $page_url;
		}

		return $tg_message;
	}

	/**
	 * Проверяет транспортный и API-результат Telegram, не раскрывая ответ пользователю.
	 *
	 * @param   mixed  $response  Тело ответа, как его вернул cURL.
	 * @param   int    $httpCode  Код ответа HTTP.
	 *
	 * @return  bool  Запрос доставлен, и Bot API вернул ok.
	 */
	private function isSuccessfulResponse($response, $httpCode)
	{
		if (!is_string($response) || $httpCode < 200 || $httpCode >= 300) {
			return false;
		}

		$payload = json_decode($response);

		return is_object($payload) && !empty($payload->ok);
	}
}
