<?php
/**
 * Email Footer
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/email-footer.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates\Emails
 * @version 10.4.0
 */

defined( 'ABSPATH' ) || exit;

$email = $email ?? null;

?>
																		</div>
																	</td>
																</tr>
															</table>
															<!-- End Content -->
														</td>
													</tr>
												</table>
												<!-- End Body -->
											</td>
										</tr>
									</table>
								</td>
							</tr>
							<tr>
								<td align="center" valign="top">
									<!-- Footer -->
									<table border="0" cellpadding="10" cellspacing="0" width="100%" id="template_footer" role="presentation">
										<tr>
											<td valign="top">
												<table border="0" cellpadding="10" cellspacing="0" width="100%" role="presentation">
													<tr>
														<td colspan="2" valign="middle" id="credit">
															<p style="margin:0 0 6px;font-size:14px;font-weight:700;color:#ffffff;">Skillzversity</p>
															<p style="margin:0 0 12px;font-size:13px;line-height:1.6;color:#dbe4f5;">Learn the skills the future pays for.</p>
															<p style="margin:0 0 14px;font-size:13px;line-height:1.7;">
																<a href="<?php echo esc_url( home_url( '/' ) ); ?>" style="color:#dbe4f5;text-decoration:none;">skillzversity.com</a> &nbsp;·&nbsp;
																<a href="<?php echo esc_url( home_url( '/courses/' ) ); ?>" style="color:#dbe4f5;text-decoration:none;">Browse courses</a> &nbsp;·&nbsp;
																<a href="https://t.me/+BQioNHPw1a03ZDM0" style="color:#dbe4f5;text-decoration:none;">Telegram community</a> &nbsp;·&nbsp;
																<a href="mailto:support@skillzversity.com" style="color:#dbe4f5;text-decoration:none;">support@skillzversity.com</a>
															</p>
															<p style="margin:0;font-size:12px;line-height:1.6;color:#93a5c4;">You are receiving this email because of an order or activity on your Skillzversity account.<br>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> Skillzversity. All rights reserved.</p>
														</td>
													</tr>
												</table>
											</td>
										</tr>
									</table>
									<!-- End Footer -->
								</td>
							</tr>
						</table>
					</div>
				</td>
				<td><!-- Deliberately empty to support consistent sizing and layout across multiple email clients. --></td>
			</tr>
		</table>
	</body>
</html>
