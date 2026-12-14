/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { chatEndpoint } from './config';
import { ACTIVE_STATUSES } from './status';

/**
 * Wait before the next poll.
 *
 * @param {number} ms Delay.
 * @returns {Promise<void>}
 */
const sleep = (ms) =>
	new Promise((resolve) => {
		window.setTimeout(resolve, ms);
	});

/**
 * Name of the error thrown when polling keeps failing to reach the server.
 *
 * @type {string}
 */
export const CONNECTION_LOST = 'ConnectionLostError';

/**
 * Longest wait between polls while the server cannot be reached.
 *
 * @type {number}
 */
const MAX_RETRY_INTERVAL = 30000;

/**
 * Whether a failed poll may work if tried again: no connection, a reply that is not JSON (a
 * proxy error page), too many requests, or a server error. Other errors (no access, not found)
 * will not change.
 *
 * @param {object} error The apiFetch error.
 * @returns {boolean}
 */
const isTransientError = (error) => {
	if (error?.name === 'AbortError') {
		return false;
	}

	const status = Number(error?.data?.status);

	return (
		error?.code === 'fetch_error' ||
		error?.code === 'invalid_json' ||
		status === 429 ||
		status >= 500
	);
};

/**
 * Find the question turn in a stored conversation.
 *
 * @param {Array} turns Storage turns.
 * @param {number} questionId Question comment ID.
 * @returns {object|undefined}
 */
const findQuestionTurn = (turns, questionId) =>
	(Array.isArray(turns) ? turns : []).find(
		(turn) => turn.role === 'user' && Number(turn.id) === Number(questionId),
	);

/**
 * Find the assistant turn after a question. Late answers superseded by a
 * newer question are skipped.
 *
 * @param {Array} turns Storage turns.
 * @param {number} questionId Question comment ID.
 * @returns {object|null}
 */
const findAnswerTurn = (turns, questionId) => {
	const list = Array.isArray(turns) ? turns : [];
	const index = list.indexOf(findQuestionTurn(list, questionId));

	if (index < 0) {
		return null;
	}

	return (
		list
			.slice(index + 1)
			.find((turn) => turn.role === 'assistant' && !turn.payload?.superseded) || null
	);
};

/**
 * Poll GET /chat/{id} until the question is terminal.
 *
 * The server times out stale jobs, so polling always ends. After the slow
 * ceiling, `onSlow` fires once and polling continues: a slow job that is
 * still working is allowed to finish.
 *
 * A poll that fails for a reason that may pass (see isTransientError()) is
 * tried again, waiting longer each time, while the job keeps running on the
 * server. After `pollRetryMs` of failures in a row, polling stops with a
 * CONNECTION_LOST error.
 *
 * @param {object} args Poll args.
 * @param {number} args.epChatId Conversation ID.
 * @param {number} args.questionId Question comment ID.
 * @param {AbortSignal} args.signal Abort signal.
 * @param {Function} [args.onProgress] Called with the question turn on each poll.
 * @param {Function} [args.onSlow] Called once when the slow ceiling elapses.
 * @returns {Promise<{status: string, answer: object|null, question: object|undefined}>}
 */
export const pollChat = async ({ epChatId, questionId, signal, onProgress, onSlow }) => {
	// Read on each poll, not at load, so the timings can change on the page.
	const settings = window.epChat || {};
	const interval = Number(settings.pollIntervalMs) > 0 ? Number(settings.pollIntervalMs) : 2000;
	const slowAfter = Number(settings.pollTimeoutMs) > 0 ? Number(settings.pollTimeoutMs) : 300000;
	const retryFor = Number(settings.pollRetryMs) > 0 ? Number(settings.pollRetryMs) : 120000;
	// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- The slow clock starts before the first poll.
	const started = Date.now();
	let slow = false;
	let failingSince = 0;
	let failures = 0;

	/* Sequential polls must wait for each GET before the next. */
	/* eslint-disable no-await-in-loop */
	for (;;) {
		if (signal?.aborted) {
			const aborted = new Error('Aborted');
			aborted.name = 'AbortError';
			throw aborted;
		}

		let response;

		try {
			response = await apiFetch({
				path: `${chatEndpoint}/${epChatId}`,
				signal,
			});
		} catch (error) {
			if (!isTransientError(error)) {
				throw error;
			}

			failingSince = failingSince || Date.now();
			failures += 1;

			if (Date.now() - failingSince >= retryFor) {
				const lost = new Error(
					__(
						'Lost the connection. The answer may still arrive: reopen the conversation later.',
						'elasticpress-labs',
					),
				);
				lost.name = CONNECTION_LOST;
				throw lost;
			}

			await sleep(Math.min(interval * 2 ** failures, MAX_RETRY_INTERVAL));
			// eslint-disable-next-line no-continue -- Poll again; the rest of the loop needs a response.
			continue;
		}

		failingSince = 0;
		failures = 0;
		const question = findQuestionTurn(response?.turns, questionId);
		const answer = findAnswerTurn(response?.turns, questionId);
		const status = question?.status || answer?.status || '';

		if (!question) {
			throw new Error(__('The question is no longer available.', 'elasticpress-labs'));
		}

		/* Only queued/running jobs are reaped, so any other status ends the poll. */
		if (!ACTIVE_STATUSES.includes(status)) {
			return { status, answer, question };
		}

		if (typeof onProgress === 'function' && question) {
			onProgress(question);
		}

		if (!slow && Date.now() - started >= slowAfter) {
			slow = true;

			if (typeof onSlow === 'function') {
				onSlow();
			}
		}

		await sleep(interval);
	}
	/* eslint-enable no-await-in-loop */
};
