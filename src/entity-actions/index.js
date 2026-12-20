/**
 * JavaScript callbacks for the WordPress 7.2 Entity Actions API.
 *
 * WordPress imports this script module only for actions registered by the
 * plugin. The floating widget owns the actual chat dispatch so the actions
 * use the same provider, session, permission, and recovery paths as normal
 * chat messages.
 */

const runAction = ( action ) => {
	return ( items, { registry, onActionPerformed } ) => {
		const handler = window.sdAiAgentEntityAction;

		if ( typeof handler !== 'function' ) {
			registry
				.dispatch( 'core/notices' )
				.createErrorNotice(
					'SD AI Agent is not available on this screen.',
					{ type: 'snackbar' }
				);
			return;
		}

		items.forEach( ( item ) => handler( { action, item } ) );
		onActionPerformed?.( items );
	};
};

export default {
	'sd-ai-agent/summarise': {
		callback: runAction( 'summarise' ),
	},
	'sd-ai-agent/generate-excerpt': {
		callback: runAction( 'generate-excerpt' ),
	},
	'sd-ai-agent/rewrite-title': {
		callback: runAction( 'rewrite-title' ),
	},
};
