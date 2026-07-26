<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Notification\VapidPublicKey;
use Nette\DI\Attributes\Inject;

abstract class SecuredPresenter extends BasePresenter
{
	#[Inject]
	public VapidPublicKey $vapidPublicKey;

	protected function startup(): void
	{
		parent::startup();

		if (!$this->getUser()->isLoggedIn()) {
			$this->rejectUnauthenticated();
		}
	}

	protected function beforeRender(): void
	{
		parent::beforeRender();

		$this->template->vapidPublicKey = $this->vapidPublicKey->value;
	}

	protected function rejectUnauthenticated(): never
	{
		$this->redirect('Sign:in');
	}
}
