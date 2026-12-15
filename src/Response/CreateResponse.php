<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Response;

use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

class CreateResponse
{
	/** @var string Amazon Gift Card gcId */
	protected $id = '';
	/** @var string Amazon Gift Card creationRequestId */
	protected $creation_request_id = '';
	/** @var string Amazon Gift Card gcClaimCode */
	protected $claim_code = '';
	/** @var float Amazon Gift Card amount */
	protected $value = 0;
	/** @var string Amazon Gift Card currency */
	protected $currency = '';
	/** @var string Amazon Gift Card status */
	protected $status = '';
	/** @var string Amazon Gift Card Expiration Date */
	protected $expiration_date = '';
	/** @var string Amazon Gift Card Expiration Date */
	protected $card_status = '';
	/** @var array<mixed> Amazon Gift Card Raw JSON as array */
	protected $raw_json = [];

	/**
	 * Response constructor for creating gift cards
	 *
	 * @param array<mixed> $json_response JSON response from web request to AWS
	 *
	 * @throws AmazonErrors if the response data is missing fields or has wrong types
	 */
	public function __construct(array $json_response)
	{
		$this->raw_json = $json_response;
		$this->parseJsonResponse($json_response);
	}

	/**
	 * Get log entry with current set log id
	 *
	 * @return array<mixed> Log array
	 */
	public function getLog(): array
	{
		return AmazonDebug::getLog(AmazonDebug::getId());
	}

	/**
	 * Gift Card ID returned from AWS. Can be used in the cancel request
	 *
	 * @return string Gift card id
	 */
	public function getId(): string
	{
		return $this->id;
	}

	/**
	 * Either the one set with the method parameter, or automatically created
	 * during get code request
	 *
	 * @return string Creation request id
	 */
	public function getCreationRequestId(): string
	{
		return $this->creation_request_id;
	}

	/**
	 * The actual gift code, recommended not to be stored anywhere and only shown
	 * to user
	 *
	 * @return string Gift order claim code on AWS
	 */
	public function getClaimCode(): string
	{
		return $this->claim_code;
	}

	/**
	 * The ordered gift code value in given currency
	 *
	 * @return float Gift order value in currency
	 */
	public function getValue(): float
	{
		return $this->value;
	}

	/**
	 * The currently set currency
	 *
	 * @return string Currency type. Eg USD, JPY, etc
	 */
	public function getCurrency(): string
	{
		return $this->currency;
	}

	/**
	 * Expiration date for the ordered gift code.
	 * eg 20220609T061446Z
	 *
	 * @return string Timestamp until when the gift code is valid. Ymd\THis\Z
	 */
	public function getExpirationDate(): string
	{
		return $this->expiration_date;
	}

	/**
	 * Gift card status. If the same creation request id is sent again and the
	 * gift card got cancled, this is reflected here
	 *
	 * @return string Gift card status
	 */
	public function getCardStatus(): string
	{
		return $this->card_status;
	}

	/**
	 * Request status
	 *
	 * @return string Request status as string: SUCCESS, FAILURE, RESEND
	 */
	public function getStatus(): string
	{
		return $this->status;
	}

	/**
	 * @Returns the request data as json string. This is a re-encode from decoded
	 * makeRequest call
	 *
	 * @return string JSON encoded string from the return values
	 */
	public function getRawJson(): string
	{
		return (json_encode($this->raw_json)) ?: '';
	}

	/**
	 * Set class variables with response data from makeRequest and return self
	 *
	 * @param  array<mixed>   $json_response JSON response as array
	 * @return CreateResponse                Return self object
	 *
	 * @throws AmazonErrors if the response data is missing fields or has wrong types
	 */
	public function parseJsonResponse(array $json_response): self
	{
		$card_info = ResponseValue::requireArray($json_response, 'cardInfo');
		$value = ResponseValue::requireArray($card_info, 'value', 'cardInfo');

		$this->id = ResponseValue::requireString($json_response, 'gcId');
		$this->creation_request_id = ResponseValue::requireString($json_response, 'creationRequestId');
		$this->claim_code = ResponseValue::requireString($json_response, 'gcClaimCode');
		$this->value = ResponseValue::requireFloat($value, 'amount', 'cardInfo.value');
		$this->currency = ResponseValue::requireString($value, 'currencyCode', 'cardInfo.value');
		// can be null (eg AWS sandbox mock F0000) or missing
		$this->expiration_date = ResponseValue::optionalString($json_response, 'gcExpirationDate');
		$this->card_status = ResponseValue::requireString($card_info, 'cardStatus', 'cardInfo');
		// SUCCESS, FAILURE, RESEND
		$this->status = ResponseValue::requireString($json_response, 'status');

		return $this;
	}
}

// __END__
