/**
 * "When the plugin is deleted" settings card for SetupScreen.
 */
import { speak } from '@wordpress/a11y';
import {
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Flex,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import ChoiceRadios from './choice-radios';
import { presetOf, presets } from './deletion-presets';
import deletionSummary from './deletion-summary';

/**
 * The data a deletion can remove, in the order shown.
 *
 * @return {Array<{name: string, label: string, help?: string}>} Choices.
 */
const dataChoices = () => [
	{
		name: 'settings',
		label: __( 'The settings', 'open-image-optimizer' ),
	},
	{
		name: 'logs',
		label: __( 'The optimization log', 'open-image-optimizer' ),
	},
	{
		name: 'queue',
		label: __( 'The queue and bulk run history', 'open-image-optimizer' ),
	},
	{
		name: 'records',
		label: __(
			'The per-image optimization records',
			'open-image-optimizer'
		),
		help: __(
			'Each image records which of its files were optimized and how. A reinstalled plugin uses them so it does not compress those images again, and to put their originals back. Keep them if you may reinstall.',
			'open-image-optimizer'
		),
	},
];

/** Why putting the originals back can leave some, and when to do it now. */
const restoreCaveat = () =>
	__(
		"Files changed by another tool since they were optimized stay as they are, and an image that can't be put back keeps its original and its record, so a reinstall can put it back. On a large library, put them back first, so deleting the plugin does not run out of time.",
		'open-image-optimizer'
	);

/**
 * @param {Object}                 props
 * @param {Object}                 props.uninstall        Current `settings.uninstall` object.
 * @param {Object}                 props.initialUninstall Saved `initialSettings.uninstall`.
 * @param {?number}                props.originalsBytes   Originals storage size, or null while unknown.
 * @param {?number}                props.versionsBytes    WebP versions storage size, or null while unknown.
 * @param {Object}                 props.restoreLink      Rendered link to Tools › Image Optimizer, or false.
 * @param {(next: Object) => void} props.onChange         Called with the updated `uninstall` object.
 */
export default function DeletionCard( {
	uninstall,
	initialUninstall,
	originalsBytes,
	versionsBytes,
	restoreLink,
	onChange,
} ) {
	// Not stored: on load, the preset the saved choices match.
	const [ preset, setPreset ] = useState( () =>
		presetOf( initialUninstall )
	);

	/**
	 * Changes deletion choices, and says what deleting would then do (only
	 * choices are announced, not the size arriving).
	 *
	 * @param {Object} changes Choices, by name.
	 */
	const chooseUninstall = ( changes ) => {
		const next = { ...uninstall, ...changes };
		onChange( next );
		speak( deletionSummary( next, originalsBytes, versionsBytes ) );
	};

	/**
	 * Picks an outcome. A preset sets its choices; Custom keeps the current
	 * ones and shows them.
	 *
	 * @param {string} name keep, noTrace or custom.
	 */
	const choosePreset = ( name ) => {
		setPreset( name );
		if ( name !== 'custom' ) {
			chooseUninstall( presets()[ name ] );
		}
	};

	return (
		<Card>
			<CardHeader>
				<h2>
					{ __(
						'When the plugin is deleted',
						'open-image-optimizer'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				<Flex direction="column" gap={ 4 }>
					<p className="description">
						{ __(
							'Choose what deleting the plugin also does. Deactivating never removes anything. These choices apply to this site only.',
							'open-image-optimizer'
						) }
					</p>
					<ChoiceRadios
						name="open-optimizer-deletion"
						legend={ __(
							'What deleting the plugin does',
							'open-image-optimizer'
						) }
						hideLegend
						selected={ preset }
						onChange={ choosePreset }
						options={ [
							{
								value: 'keep',
								label: __(
									'Keep everything',
									'open-image-optimizer'
								),
								description: __(
									'Optimized images, their originals, the settings and the history stay. Reinstalling carries on where it left off.',
									'open-image-optimizer'
								),
							},
							{
								value: 'noTrace',
								label: __(
									'Leave no trace',
									'open-image-optimizer'
								),
								description: `${ __(
									'Puts the original images back, then removes everything the plugin added.',
									'open-image-optimizer'
								) } ${ restoreCaveat() }`,
								children: preset === 'noTrace' && restoreLink,
							},
							{
								value: 'custom',
								label: __( 'Custom', 'open-image-optimizer' ),
								description: __(
									'Choose what happens to the images, and which data is removed.',
									'open-image-optimizer'
								),
								children: preset === 'custom' && (
									<Flex direction="column" gap={ 4 }>
										<ChoiceRadios
											name="open-optimizer-deletion-images"
											legend={ __(
												'Images',
												'open-image-optimizer'
											) }
											selected={ uninstall.images }
											onChange={ ( images ) =>
												chooseUninstall( { images } )
											}
											options={ [
												{
													value: 'keep',
													label: __(
														'Leave them optimized and keep the originals',
														'open-image-optimizer'
													),
													description: __(
														'A reinstall carries on where it left off.',
														'open-image-optimizer'
													),
												},
												{
													value: 'delete',
													label: __(
														'Leave them optimized and delete the originals',
														'open-image-optimizer'
													),
													description: __(
														"Original images can't be put back afterwards.",
														'open-image-optimizer'
													),
												},
												{
													value: 'restore',
													label: __(
														'Put the original images back, then delete the originals',
														'open-image-optimizer'
													),
													description:
														restoreCaveat(),
													children:
														uninstall.images ===
															'restore' &&
														restoreLink,
												},
											] }
										/>
										<fieldset>
											<legend
												style={ {
													fontWeight: 600,
													marginBlockEnd: '0.5rem',
												} }
											>
												{ __(
													'Also remove',
													'open-image-optimizer'
												) }
											</legend>
											<Flex direction="column" gap={ 3 }>
												{ dataChoices().map(
													( choice ) => (
														<CheckboxControl
															key={ choice.name }
															__nextHasNoMarginBottom
															label={
																choice.label
															}
															help={ choice.help }
															checked={
																uninstall[
																	choice.name
																]
															}
															onChange={ (
																value
															) =>
																chooseUninstall(
																	{
																		[ choice.name ]:
																			value,
																	}
																)
															}
														/>
													)
												) }
											</Flex>
										</fieldset>
									</Flex>
								),
							},
						] }
					/>
					<p>
						{ deletionSummary(
							uninstall,
							originalsBytes,
							versionsBytes
						) }
					</p>
				</Flex>
			</CardBody>
		</Card>
	);
}
