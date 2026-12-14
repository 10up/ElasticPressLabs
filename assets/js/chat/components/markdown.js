/* eslint-disable react/no-array-index-key -- Parsed Markdown is static and never reordered, so a token's position is a stable key. */

/**
 * External dependencies.
 */
import { Lexer } from 'marked';

/**
 * WordPress dependencies.
 */
import { Component, useMemo, WPElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { siteHosts } from '../config';

/**
 * Link protocols an answer may use. Anything else renders as plain text.
 */
const SAFE_URL = /^(https?:|mailto:)/i;

/**
 * Get the host of a link that leaves this site. The model writes its answer from indexed
 * content and from the question, so either can make it link anywhere: the reader should see
 * that a link goes somewhere else before following it.
 *
 * @param {string} href Link URL.
 * @returns {string} The host name, or an empty string for a link to this site or an email.
 */
export const getExternalHost = (href) => {
	let url;

	try {
		url = new URL(href, window.location.href);
	} catch (e) {
		return '';
	}

	if (!/^https?:$/.test(url.protocol)) {
		return '';
	}

	const host = url.hostname.toLowerCase();

	return host === window.location.hostname.toLowerCase() || siteHosts.includes(host) ? '' : host;
};

/**
 * Link in an answer. Links to other sites get an arrow and their host name.
 *
 * @param {object} props Component props.
 * @param {string} props.href Link URL.
 * @param {Array} props.children Link text.
 * @returns {WPElement}
 */
const Link = ({ href, children }) => {
	const externalHost = getExternalHost(href);

	return (
		<a
			className={externalHost ? 'ep-ai-chat-markdown__external-link' : undefined}
			href={href}
			rel="noreferrer noopener"
			target="_blank"
			title={externalHost || undefined}
		>
			{children}
			{externalHost ? (
				<>
					<span aria-hidden="true" className="ep-ai-chat-markdown__external-icon">
						↗
					</span>
					<span className="screen-reader-text">
						{sprintf(
							/* translators: %s: Host name of the linked site. */
							__('(external site: %s)', 'elasticpress-labs'),
							externalHost,
						)}
					</span>
				</>
			) : null}
		</a>
	);
};

/**
 * Read-only task list checkbox.
 *
 * @param {object} props Component props.
 * @param {boolean} props.checked Whether the task is done.
 * @returns {WPElement}
 */
const Checkbox = ({ checked }) => (
	<input
		checked={!!checked}
		className="ep-ai-chat-markdown__checkbox"
		disabled
		readOnly
		type="checkbox"
	/>
);

/**
 * Render inline tokens (emphasis, links, code, text).
 *
 * @param {Array} tokens Inline tokens from `marked`.
 * @param {Function} renderText Renders a text leaf, e.g. to add citation buttons.
 * @param {string} key Key prefix.
 * @returns {Array}
 */
const renderInline = (tokens, renderText, key) =>
	(tokens || []).map((token, index) => {
		const id = `${key}-${index}`;

		switch (token.type) {
			case 'strong':
				return <strong key={id}>{renderInline(token.tokens, renderText, id)}</strong>;
			case 'em':
				return <em key={id}>{renderInline(token.tokens, renderText, id)}</em>;
			case 'del':
				return <del key={id}>{renderInline(token.tokens, renderText, id)}</del>;
			case 'codespan':
				return <code key={id}>{token.text}</code>;
			case 'br':
				return <br key={id} />;
			case 'checkbox':
				return <Checkbox checked={token.checked} key={id} />;
			case 'link':
				if (!SAFE_URL.test(token.href || '')) {
					return renderInline(token.tokens, renderText, id);
				}

				return (
					<Link href={token.href} key={id}>
						{renderInline(token.tokens, renderText, id)}
					</Link>
				);
			case 'text':
				return token.tokens
					? renderInline(token.tokens, renderText, id)
					: renderText(token.text, id);
			default:
				// `escape`, `html`, `image`, and anything new: show the raw text, never markup.
				return renderText(token.text ?? token.raw ?? '', id);
		}
	});

/**
 * Render block tokens (paragraphs, lists, headings, code blocks).
 *
 * @param {Array} tokens Block tokens from `marked`.
 * @param {Function} renderText Renders a text leaf.
 * @param {string} key Key prefix.
 * @returns {Array}
 */
const renderBlocks = (tokens, renderText, key) =>
	(tokens || []).map((token, index) => {
		const id = `${key}-${index}`;

		switch (token.type) {
			case 'space':
				return null;
			case 'paragraph':
				return <p key={id}>{renderInline(token.tokens, renderText, id)}</p>;
			case 'heading': {
				// Answers sit inside a card, so start below the screen's own headings.
				const Tag = `h${Math.min(6, token.depth + 2)}`;

				return <Tag key={id}>{renderInline(token.tokens, renderText, id)}</Tag>;
			}
			case 'list': {
				const Tag = token.ordered ? 'ol' : 'ul';

				return (
					<Tag
						key={id}
						start={token.ordered && token.start !== 1 ? token.start : undefined}
					>
						{token.items.map((item, itemIndex) => (
							<li key={`${id}-${itemIndex}`}>
								{renderBlocks(item.tokens, renderText, `${id}-${itemIndex}`)}
							</li>
						))}
					</Tag>
				);
			}
			case 'blockquote':
				return (
					<blockquote key={id}>{renderBlocks(token.tokens, renderText, id)}</blockquote>
				);
			case 'code':
				return (
					<pre key={id}>
						<code>{token.text}</code>
					</pre>
				);
			case 'hr':
				return <hr key={id} />;
			case 'checkbox':
				// Task list item: `- [ ] …` / `- [x] …`.
				return <Checkbox checked={token.checked} key={id} />;
			case 'table':
				return (
					<table key={id}>
						<thead>
							<tr>
								{token.header.map((cell, cellIndex) => (
									<th key={`${id}-h${cellIndex}`}>
										{renderInline(
											cell.tokens,
											renderText,
											`${id}-h${cellIndex}`,
										)}
									</th>
								))}
							</tr>
						</thead>
						<tbody>
							{token.rows.map((row, rowIndex) => (
								<tr key={`${id}-r${rowIndex}`}>
									{row.map((cell, cellIndex) => (
										<td key={`${id}-r${rowIndex}-${cellIndex}`}>
											{renderInline(
												cell.tokens,
												renderText,
												`${id}-r${rowIndex}-${cellIndex}`,
											)}
										</td>
									))}
								</tr>
							))}
						</tbody>
					</table>
				);
			case 'text':
				// Tight list items hold `text` tokens directly.
				return token.tokens
					? renderInline(token.tokens, renderText, id)
					: renderText(token.text, id);
			default:
				return <p key={id}>{renderText(token.raw || '', id)}</p>;
		}
	});

/**
 * Answer text as plain paragraphs, for when the Markdown cannot be read or rendered.
 *
 * @param {object} props Component props.
 * @param {string} props.content Answer text.
 * @param {Function} props.renderText Renders a text leaf.
 * @returns {WPElement}
 */
const PlainText = ({ content, renderText }) => (
	<div className="ep-ai-chat-markdown ep-ai-chat-markdown--plain">
		{String(content || '')
			.split(/\n{2,}/)
			.map((paragraph, index) => (
				// eslint-disable-next-line react/no-array-index-key -- Split text is static, so its position is a stable key.
				<p key={`plain-${index}`}>{renderText(paragraph, `plain-${index}`)}</p>
			))}
	</div>
);

/**
 * Shows the answer as plain text if rendering its Markdown throws, so one answer does not take
 * down the whole screen.
 */
class MarkdownBoundary extends Component {
	/**
	 * Constructor.
	 *
	 * @param {object} props Component props.
	 */
	constructor(props) {
		super(props);
		this.state = { failed: false };
	}

	/**
	 * Remember that rendering failed.
	 *
	 * @returns {object} New state.
	 */
	static getDerivedStateFromError() {
		return { failed: true };
	}

	/**
	 * Try the Markdown again when the text changes.
	 *
	 * @param {object} previous Previous props.
	 * @returns {void}
	 */
	componentDidUpdate(previous) {
		const { failed } = this.state;
		const { content } = this.props;

		if (failed && previous.content !== content) {
			// eslint-disable-next-line react/no-did-update-set-state -- Reset only when the text changes.
			this.setState({ failed: false });
		}
	}

	/**
	 * Render the Markdown, or the plain text after a failure.
	 *
	 * @returns {WPElement}
	 */
	render() {
		const { children, content, renderText } = this.props;
		const { failed } = this.state;

		return failed ? <PlainText content={content} renderText={renderText} /> : children;
	}
}

/**
 * The Markdown, or the plain text when `marked` cannot read it (for example, nesting too deep
 * for its parser).
 *
 * @param {object} props Component props.
 * @param {string} props.content Markdown text.
 * @param {Function} props.renderText Renders a text leaf.
 * @returns {WPElement}
 */
const MarkdownBody = ({ content, renderText }) => {
	// Parse only when the text changes: the thread re-renders on every poll.
	const tokens = useMemo(() => {
		try {
			return Lexer.lex(content || '', { gfm: true, breaks: true });
		} catch (error) {
			return null;
		}
	}, [content]);

	if (!tokens) {
		return <PlainText content={content} renderText={renderText} />;
	}

	return <div className="ep-ai-chat-markdown">{renderBlocks(tokens, renderText, 'md')}</div>;
};

/**
 * Answer text as Markdown, rendered to React elements. No HTML string is
 * ever injected: raw HTML in the answer shows as text. Text that cannot be
 * read or rendered as Markdown shows as plain text.
 *
 * @param {object} props Component props.
 * @param {string} props.content Markdown text.
 * @param {Function} [props.renderText] Renders a text leaf. Defaults to the text itself.
 * @returns {WPElement}
 */
export default ({ content, renderText = (text) => text }) => (
	<MarkdownBoundary content={content} renderText={renderText}>
		<MarkdownBody content={content} renderText={renderText} />
	</MarkdownBoundary>
);
