<?php
namespace Joomla\Module\WedalJoomlaCallback\Site\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Utility\Utility;
use Joomla\Filesystem\File;

/**
 * Вложения заявки: приём загруженных файлов, проверка типа, хранение в tmp_path на время отправки и удаление после неё.
 */
final class AttachmentHelper
{
	private const SAFE_ATTACHMENT_TYPES = array(
		'jpg' => array('image/jpeg'),
		'jpeg' => array('image/jpeg'),
		'png' => array('image/png'),
		'gif' => array('image/gif'),
		'webp' => array('image/webp'),
		'avif' => array('image/avif'),
		'bmp' => array('image/bmp', 'image/x-ms-bmp'),
		'tif' => array('image/tiff'),
		'tiff' => array('image/tiff'),
		'pdf' => array('application/pdf'),
		'doc' => array('application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2'),
		'docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'),
		'xls' => array('application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2'),
		'xlsx' => array('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'),
	);

	// Правило accept по умолчанию: совпадает со значением настройки attachmentformat в манифесте и покрывает белый список SAFE_ATTACHMENT_TYPES целиком. Пустое правило означает именно его, а не отказ во вложении.
	private const DEFAULT_ATTACHMENT_ACCEPT = 'image/*,.pdf,.doc,.docx,.xls,.xlsx';

	/** @var object Приложение Joomla. */
	private $app;

	/** @var string[] Пути файлов, записанных в tmp_path за время запроса. */
	private $storedPaths = array();

	/**
	 * Создаёт помощник вложений заявки.
	 *
	 * @param   object  $app  Приложение Joomla.
	 */
	public function __construct($app)
	{
		$this->app = $app;
	}

	/**
	 * Имена выбранных посетителем файлов — значения полей file для проверки формы.
	 *
	 * @param   WedalJoomlaCallbackHelper  $form  Форма с параметрами модуля.
	 *
	 * @return  string[]  Имена файлов по именам полей; пустая строка — файл не выбран.
	 */
	public function getFileNames($form)
	{
		$names = array();

		foreach ($this->getFieldNames($form) as $file_field_name) {
			$names[$file_field_name] = implode(', ', array_column($this->getUploadedFiles($file_field_name), 'name'));
		}

		return $names;
	}

	/**
	 * Проверяет выбранные посетителем файлы, ничего не сохраняя.
	 *
	 * @param   WedalJoomlaCallbackHelper  $form  Форма с параметрами модуля.
	 *
	 * @return  string[]  Тексты для посетителя о файлах, которые нельзя принять.
	 */
	public function check($form)
	{
		$errors = array();

		foreach ($this->getFieldNames($form) as $file_field_name) {
			$accept = $this->getAcceptRule($file_field_name, $form);

			foreach ($this->getUploadedFiles($file_field_name) as $file) {
				$error = $this->getRejection($file_field_name, $file, $accept);

				if ($error !== null) {
					$errors[] = Text::sprintf($error, $this->getDisplayName($file['name']), HTMLHelper::_('number.bytes', Utility::getMaxUploadSize()));
				}
			}
		}

		return $errors;
	}

	/**
	 * Принимает вложения всех полей формы типа file: дополнительных полей и штатного поля модуля.
	 *
	 * @param   WedalJoomlaCallbackHelper  $form  Форма с параметрами модуля.
	 *
	 * @return  array[]  Принятые файлы — в том виде, в каком их отдаёт receiveField().
	 */
	public function receive($form)
	{
		$files = array();

		foreach ($this->getFieldNames($form) as $file_field_name) {
			$files = array_merge($files, $this->receiveField($file_field_name, $form));
		}

		return $files;
	}

	/**
	 * Принимает файлы одного поля: проверяет тип и переносит файл в tmp_path под случайным именем.
	 *
	 * Сбой записи — исключение File::upload().
	 *
	 * @param   string                     $file_field_name  Имя поля вложения.
	 * @param   WedalJoomlaCallbackHelper  $form             Форма с параметрами модуля.
	 *
	 * @return  array  Принятые файлы: к каждому добавлены stored_name, mime_type и path.
	 */
	public function receiveField($file_field_name, $form)
	{
		$accept = $this->getAcceptRule($file_field_name, $form);
		$returned_files = array();

		foreach ($this->getUploadedFiles($file_field_name) as $key => $file)
		{
			if ($this->getRejection($file_field_name, $file, $accept) !== null) {
				continue;
			}

			$mimeType = $this->detectMimeType($file);
			$storedName = bin2hex(random_bytes(16)) . '.' . $this->getExtension($file);
			$dest = $this->app->get('tmp_path') . '/' . $storedName;

			// До записи: upload() может бросить исключение, уже перенеся файл.
			$this->storedPaths[] = $dest;
			File::upload($file['tmp_name'], $dest);

			$file['stored_name'] = $storedName;
			$file['mime_type'] = $mimeType;
			$file['path'] = $dest;
			$returned_files[$key] = $file;
		}

		return $returned_files;
	}

	/**
	 * Удаляет из tmp_path всё, что записал помощник. Вызывается, когда заявка обработана, —
	 * даже если обработка оборвалась на середине.
	 *
	 * @return  void
	 */
	public function cleanup()
	{
		foreach ($this->storedPaths as $path) {
			if (is_file($path)) {
				File::delete($path);
			}
		}

		$this->storedPaths = array();
	}

	/**
	 * Имена полей с вложениями, каждое один раз: при включённых дополнительных полях
	 * штатное поле тоже лежит в наборе customfields.
	 *
	 * @param   WedalJoomlaCallbackHelper  $form  Форма с параметрами модуля.
	 *
	 * @return  string[]
	 */
	private function getFieldNames($form)
	{
		$names = array();

		foreach ($form->form->getFieldset('customfields') as $field) {
			if ($field->getAttribute('type') == 'file' && !empty($field->getAttribute('name'))) {
				$names[] = $field->getAttribute('name');
			}
		}

		if ($form->params->get('showattachment')) {
			$names[] = 'attachments';
		}

		return array_unique($names);
	}

	/**
	 * Причина, по которой файл нельзя принять. Отказ записывается в журнал.
	 *
	 * @param   string  $file_field_name  Имя поля вложения.
	 * @param   array   $file             Файл из getUploadedFiles().
	 * @param   string  $accept           Правило accept поля.
	 *
	 * @return  string|null  Языковая константа для посетителя либо null, если файл годен.
	 */
	private function getRejection($file_field_name, array $file, $accept)
	{
		if (in_array($file['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
			$this->logRejectedAttachment($file_field_name, $file, false, 'the file is too large');

			return 'MOD_WEDAL_JOOMLA_CALLBACK_ATTACHMENT_ERROR_SIZE';
		}

		if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
			$this->logRejectedAttachment($file_field_name, $file, false, sprintf('the upload failed with the PHP error %d', $file['error']));

			return 'MOD_WEDAL_JOOMLA_CALLBACK_ATTACHMENT_ERROR_UPLOAD';
		}

		$mimeType = $this->detectMimeType($file);

		if (!$this->isValidFileType($this->getExtension($file), $mimeType, $accept) || !InputFilter::isSafeFile($file)) {
			$this->logRejectedAttachment($file_field_name, $file, $mimeType, 'the type is not allowed');

			return 'MOD_WEDAL_JOOMLA_CALLBACK_ATTACHMENT_ERROR_TYPE';
		}

		return null;
	}

	/**
	 * @param   array  $file  Файл из getUploadedFiles().
	 *
	 * @return  string|false  Тип содержимого, определённый finfo.
	 */
	private function detectMimeType(array $file)
	{
		return (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
	}

	/**
	 * @param   array  $file  Файл из getUploadedFiles().
	 *
	 * @return  string  Расширение из имени файла в нижнем регистре.
	 */
	private function getExtension(array $file)
	{
		return strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
	}

	/**
	 * Имя файла для сообщения посетителю. 
	 *
	 * @param   string  $name  Имя файла, присланное посетителем.
	 *
	 * @return  string
	 */
	private function getDisplayName($name)
	{
		return mb_strimwidth(strip_tags(mb_scrub($name, 'UTF-8')), 0, 100, '...', 'UTF-8');
	}

	/**
	 * Файлы поля, выбранные посетителем.
	 *
	 * @param   string  $file_field_name  Имя поля вложения.
	 *
	 * @return  array  Список файлов, у каждого непустое имя.
	 */
	private function getUploadedFiles($file_field_name)
	{
		// Без raw Joomla 4 и 5 молча отдают null вместо всех файлов поля, если хотя бы один небезопасен. Их отсеивает getRejection().
		$files = $this->app->getInput()->files->get($file_field_name, null, 'raw');

		if (!is_array($files) || $files === array()) {
			return array();
		}

		if (array_key_exists('tmp_name', $files) && !is_array($files['tmp_name'])) {
			$files = array($files);
		}

		$normalized = array();

		foreach ($files as $key => $file) {
			if (is_array($file) && !empty($file['name']) && !is_array($file['name'])) {
				$normalized[$key] = $file;
			}
		}

		return $normalized;
	}

	/**
	 * Возвращает правило accept для поля вложения.
	 *
	 * @param   string                     $file_field_name  Имя поля вложения.
	 * @param   WedalJoomlaCallbackHelper  $form             Форма с параметрами модуля.
	 *
	 * @return  string  Правило accept поля либо правило по умолчанию.
	 */
	private function getAcceptRule($file_field_name, $form)
	{
		if ($file_field_name === 'attachments') {
			$accept = trim((string) $form->params->get('attachmentformat', ''));
		} else {
			$field = $form->form->getField($file_field_name);
			$accept = $field ? trim((string) $field->getAttribute('accept')) : '';
		}

		return $accept === '' ? self::DEFAULT_ATTACHMENT_ACCEPT : $accept;
	}

	/**
	 * Записывает причину, по которой вложение не принято.
	 *
	 * @param   string       $file_field_name  Имя поля вложения.
	 * @param   array        $file             Файл из getUploadedFiles().
	 * @param   string|bool  $mimeType         Тип содержимого, определённый finfo, либо false.
	 * @param   string       $reason           Причина отказа.
	 *
	 * @return  void
	 */
	private function logRejectedAttachment($file_field_name, array $file, $mimeType, $reason)
	{
		LogHelper::add(sprintf(
			'The attachment from the field "%s" was rejected: %s (extension "%s", detected type "%s").',
			$this->forLog($file_field_name, '/^[a-z0-9_\-]{1,64}$/i'),
			$reason,
			$this->forLog($this->getExtension($file), '/^[a-z0-9]{1,10}$/i'),
			$this->forLog($mimeType, '#^[a-z0-9.+\-]+/[a-z0-9.+\-]+$#i')
		));
	}

	/**
	 * Расширение файла приходит из его имени, то есть от посетителя. В журнал попадает только значение подходящей формы: остальное — 'unknown', иначе строку журнала можно было бы разорвать переводом строки и подделать в ней запись любого уровня.
	 *
	 * @param   mixed   $value    Значение, предназначенное для журнала.
	 * @param   string  $pattern  Образец допустимой формы значения.
	 *
	 * @return  string
	 */
	private function forLog($value, $pattern)
	{
		return is_string($value) && preg_match($pattern, $value) ? strtolower($value) : 'unknown';
	}

	/**
	 * Сверяет расширение и MIME-тип файла с разрешёнными форматами.
	 *
	 * @param   string  $file_ext  Расширение из имени файла.
	 * @param   string  $filetype  Тип содержимого, определённый finfo.
	 * @param   string  $accept    Правило accept поля вложения.
	 *
	 * @return  bool  Файл разрешён и белым списком, и правилом accept.
	 */
	public function isValidFileType($file_ext, $filetype, $accept) {

		if (!$accept || !is_string($filetype) || !is_string($file_ext)) {
			return false;
		}

		$file_ext = strtolower($file_ext);
		$filetype = strtolower($filetype);
		$accept = strtolower($accept);

		// Первый рубеж — белый список
		if (!isset(self::SAFE_ATTACHMENT_TYPES[$file_ext])
			|| !in_array($filetype, self::SAFE_ATTACHMENT_TYPES[$file_ext], true)) {
			return false;
		}

		$rules_ext = array();
		$rules_mime = array();
		$rules_full_mime = array();

		//Разбираем все правила на отдельные расширения и MIME
		foreach (explode(',', str_replace(' ', '', $accept)) as $accept_rule) {
			if (strripos($accept_rule,'/')) {
				if (strripos($accept_rule,'/*')) {
					$rules_full_mime[] = stristr($accept_rule,'/*',true);
				} else {
					$rules_mime[] = $accept_rule;
				}

			} else {
				$rules_ext[] = $accept_rule;
			}
		}

		// Второй рубеж — правило accept формы: оно может только сузить белый список.
		if (in_array($file_ext, $rules_ext, true) || in_array('.' . $file_ext, $rules_ext, true)) {
			return true;
		}

		if (in_array($filetype, $rules_mime, true)) {
			return true;
		}

		//Остается случай, когда accept задан в формате image/*
		return in_array(stristr($filetype,'/',true), $rules_full_mime, true);
	}
}
