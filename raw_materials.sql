-- phpMyAdmin SQL Dump
-- version 5.2.2
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: May 17, 2026 at 11:43 PM
-- Server version: 5.7.44-48
-- PHP Version: 8.3.31

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `talhagr1_bond`
--

-- --------------------------------------------------------

--
-- Table structure for table `raw_materials`
--

CREATE TABLE `raw_materials` (
  `id` int(11) NOT NULL,
  `sl_no` int(11) DEFAULT NULL,
  `description` varchar(255) NOT NULL,
  `hs_code` varchar(50) DEFAULT NULL,
  `prappota_start_date` date DEFAULT NULL,
  `prappota_expiry_date` date DEFAULT NULL,
  `total_import` decimal(15,2) DEFAULT '0.00',
  `import_bond_benefits` decimal(15,2) DEFAULT '0.00',
  `local_import_im4` decimal(15,2) NOT NULL DEFAULT '0.00',
  `remaining_balance` decimal(15,2) DEFAULT '0.00',
  `unit_name` varchar(50) DEFAULT NULL,
  `bonded_ware_house_1` varchar(50) DEFAULT NULL,
  `bonded_ware_house_2` varchar(50) DEFAULT NULL,
  `bonded_ware_house_3` varchar(50) DEFAULT NULL,
  `source_file` varchar(255) DEFAULT NULL,
  `source_sheet` varchar(255) DEFAULT NULL,
  `source_row_start` int(11) DEFAULT NULL,
  `source_row_end` int(11) DEFAULT NULL,
  `source_notes` text,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Dumping data for table `raw_materials`
--

INSERT INTO `raw_materials` (`id`, `sl_no`, `description`, `hs_code`, `prappota_start_date`, `prappota_expiry_date`, `total_import`, `import_bond_benefits`, `local_import_im4`, `remaining_balance`, `unit_name`, `bonded_ware_house_1`, `bonded_ware_house_2`, `bonded_ware_house_3`, `source_file`, `source_sheet`, `source_row_start`, `source_row_end`, `source_notes`, `created_at`, `updated_at`) VALUES
(2, 2, 'Medium Paper/\nMulty ply coated Solid Bleached Board\n', NULL, '2025-03-14', '2026-03-13', 4.00, 3.00, 0.00, 0.00, 'ZZAL', ' Bonded  ', ' Bonded  ', ' Bonded  ', NULL, NULL, NULL, NULL, NULL, '2026-01-11 09:53:42', '2026-04-26 05:16:31'),
(5, 5, 'Art Card/Solid Card/\nPS Plate/Thermal Plate', NULL, '2025-03-14', '2026-03-13', 220.00, 103.15, 0.00, 0.00, 'ZZAL', ' Bonded  ', ' Bonded  ', ' Bonded  ', NULL, NULL, NULL, NULL, NULL, '2026-01-11 09:53:42', '2026-04-26 05:16:31'),
(6, 6, 'Ivory  Board', NULL, '2025-03-14', '2026-03-13', 337.00, 149.81, 0.00, 0.00, 'ZZAL', ' Bonded  ', ' Bonded  ', ' Bonded  ', NULL, NULL, NULL, NULL, NULL, '2026-01-11 09:53:42', '2026-04-26 05:16:31'),
(10, 10, 'Coated Narrow Woven /\nPlyester Satin Ribbon', NULL, '2025-03-14', '2026-03-13', 26.50, 25.92, 0.00, 0.58, 'ZZAL', ' Bonded  ', ' Bonded  ', ' Bonded  ', NULL, NULL, NULL, NULL, NULL, '2026-01-11 09:53:42', '2026-04-26 05:16:31'),
(17, 17, '100% Spun Polyester/Cotton Sweing Thread/Yarn\nor Other Multiple (Folded) of Polyester Yarn', NULL, '2025-03-14', '2026-03-13', 277.00, 177.51, 0.00, 0.00, 'ZZAL', ' Bonded  ', ' Bonded  ', ' Bonded  ', NULL, NULL, NULL, NULL, NULL, '2026-01-11 09:53:42', '2026-04-26 05:16:31'),
(32, 1, 'Kraft Liner/White Liner paper', NULL, '2025-03-14', '2026-03-13', 5743.00, 4894.06, 0.00, 848.94, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 6, 6, 'Source lines: Kraft Liner/White Liner paper [4804.11.00, 4804.31.00, 4804.41.00, 4801.51.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(33, 2, 'Medium Paper/ Multy ply coated Solid Bleached Board', NULL, '2025-03-14', '2026-03-13', 4097.00, 3329.63, 0.00, 767.37, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 7, 7, 'Source lines: Medium Paper/ Multy ply coated Solid Bleached Board [4805.11.00, 4805.24.00, 4805.92.90, 4805.93.90, 4810.92.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(34, 3, 'All kinds of starch', NULL, '2025-03-14', '2026-03-13', 400.00, 319.02, 0.00, 80.98, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 8, 8, 'Source lines: All kinds of starch [3505.10.00, 1108.14.00, 1108.12.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(35, 4, 'Duplex Board', NULL, '2025-03-14', '2026-03-13', 167.00, 114.31, 0.00, 52.69, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 9, 9, 'Source lines: Duplex Board [4810.92.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(36, 5, 'Art Card/Solid Card/ PS Plate/Thermal Plate', NULL, '2025-03-14', '2026-03-13', 220.00, 103.15, 0.00, 116.85, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 10, 10, 'Source lines: Art Card/Solid Card/ PS Plate/Thermal Plate [4810.99.00, 4810.99.90, 4802.69.00, 3701.30.20, 3701.30.10, 3701.30.90]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(37, 6, 'Ivory Board', NULL, '2025-03-14', '2026-03-13', 337.00, 149.81, 0.00, 187.19, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 11, 11, 'Source lines: Ivory Board [4810.99.00, 4810.99.90]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(38, 7, 'Printing Ink', NULL, '2025-03-14', '2026-03-13', 10.50, 9.46, 0.00, 1.04, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 12, 12, 'Source lines: Printing Ink [3215.19.90, 3215.11.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(39, 8, 'Tissue Paper', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 13, 13, 'Source lines: Tissue Paper [4803.00.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(40, 9, 'PVC Film', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 14, 14, 'Source lines: PVC Film [3920.49.10]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(41, 10, 'Coated Narrow Woven / Plyester Satin Ribbon', NULL, '2025-03-14', '2026-03-13', 26.50, 25.92, 0.00, 0.58, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 15, 15, 'Source lines: Coated Narrow Woven / Plyester Satin Ribbon [5806.32.90, 5806.39.00, 5903.90.90, 5807.90.00, 5807.10.00, 5806.32.10]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(42, 11, 'PP (Film Grade)', NULL, '2025-03-14', '2026-03-13', 40.90, 35.00, 0.00, 5.90, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 16, 16, 'Source lines: PP (Film Grade) [3902.10.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(43, 12, 'LDPE/LLDPE/HDPE', NULL, '2025-03-14', '2026-03-13', 836.50, 757.40, 0.00, 79.10, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 17, 17, 'Source lines: LDPE/LLDPE/HDPE [3901.10.00, 3901.20.90, 3901.40.00, 3901.10.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(44, 13, 'Adhesive Tape', NULL, '2025-03-14', '2026-03-13', 0.12, 0.00, 0.00, 0.12, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 18, 18, 'Source lines: Adhesive Tape [3919.10.00, 3919.90.10]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(45, 14, 'OPP Gum Tape', NULL, '2025-03-14', '2026-03-13', 85.00, 73.84, 0.00, 11.16, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 19, 19, 'Source lines: OPP Gum Tape [3919.90.10]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(46, 15, 'Thinner', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 20, 20, 'Source lines: Thinner [3814.00.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(47, 16, 'Flexo Graphic Printing INK', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 21, 21, 'Source lines: Flexo Graphic Printing INK [3215.19.00, 3215.11.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(48, 17, '100% Spun Polyester/Cotton Sweing Thread/Yarn or Other Multiple (Folded) of Polyester Yarn', NULL, '2025-03-14', '2026-03-13', 277.00, 177.51, 0.00, 99.49, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 22, 22, 'Source lines: 100% Spun Polyester/Cotton Sweing Thread/Yarn or Other Multiple (Folded) of Polyester Yarn [5401.10.00, 5204.11.00, 5402.39.00, 5402.62.00]', '2026-04-26 05:14:06', '2026-05-18 04:24:30'),
(49, 18, 'Silicon Oil', NULL, '2025-03-14', '2026-03-13', 8.50, 5.00, 0.00, 3.50, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 23, 23, 'Source lines: Silicon Oil [3910.00.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(50, 19, '100% Polyester Taxured Yarn', NULL, '2025-03-14', '2026-03-13', 31.50, 23.74, 0.00, 7.76, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 24, 24, 'Source lines: 100% Polyester Taxured Yarn [5402.33.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(51, 20, 'Polyester Yarn', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 25, 25, 'Source lines: Polyester Yarn [5402.47.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(52, 21, 'Rubber Thread', NULL, '2025-03-14', '2026-03-13', 21.50, 20.00, 0.00, 1.50, 'ZZAL', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 26, 26, 'Source lines: Rubber Thread [4007.00.00, 4001.10.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(53, 22, 'Self Adhesive Film', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 27, 27, 'Source lines: Self Adhesive Film [3919.90.99]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(54, 23, 'Flexo Graphic Printining Plate/Nylon Plate', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 28, 28, 'Source lines: Flexo Graphic Printining Plate/Nylon Plate [8442.50.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(55, 24, 'Aluminium/PS Plate', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 29, 29, 'Source lines: Aluminium/PS Plate [3701.30.10, 3701.30.90]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(56, 25, 'Zipper/Splider', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 30, 30, 'Source lines: Zipper/Splider [9607.19.00, 9607.20.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(57, 26, 'Aluminium Ware/Plate for Nylon or Coel Zipper', NULL, '2025-03-14', '2026-03-13', 0.00, 0.00, 0.00, 0.00, 'ZZAL', NULL, NULL, NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 31, 31, 'Source lines: Aluminium Ware/Plate for Nylon or Coel Zipper [7605.19.00, 7606.12.00]', '2026-04-26 05:14:06', '2026-04-26 05:14:06'),
(58, 1, 'All Kinds Of Dyes', NULL, '2025-06-06', '2026-06-05', 172.00, 109.97, 0.00, 62.03, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 37, 47, 'Source lines: Reactive Dyes. [3204.16.00] | Fluoresent Brightening Agents [3204.20.00] | Other, Synthetic Organic Coloring Matter/Sulphur Dyes [3204.19.00] | Synthetic Organic Products Used as Luminophores. [3204.90.00] | Disperse Dyes. [3204.11.00] | AZO Dyes, [3204.13.10] | Other basic dyes and preparation [3204.13.90] | Pigments Dyes [3204.17.00] | Acid Dyes [3204.12.00] | Direct Dyes. [3204.14.00] | Vat Dyes [3204.15.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(59, 1, 'All Kinds Of Yarn', NULL, '2025-06-06', '2026-06-05', 15550.00, 6100.00, 0.00, 9450.00, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 49, 71, 'Source lines: Combed Single Cotton Yarn [5205.21.00] | Uncombed Single Cotton Yarn [5206.11.00] | Uncombed Sin.Cot.Yarn [5205.11.00] | Combed Cabled Cotton Yarn [5205.42.00] | Single Yarn, Artificial Staple Fibres, Nprs [5510.11.00] | Yarn of Synthetic Staple fibres, other/Polyester Staple Fibres, Mixed With Cotton, Nprs [5509.53.00] | Yarn,Polyester Staple Fibres,Nes,Nprs(Exl.Arti/Wool/Cotton Staplefibre [5509.59.00] | Synthetic Filament Yarn, Polyester Yarn [5402.33.00] | Synthetic Filament Yarn , Nylon Yarn [5402.31.00] | Yarn of artificial Staple fibres, Other [5510.90.00] | Cotton Yarn, Other [5207.90.00] | Synthetic Filament Yarn, Other [5402.69.00] | Single Yarn/ PVA Yarn / PVA Film [5509.41.00] | Other, of polypropylene yarn [5402.48.00] | - Single yarn, of uncombed fibres [5205.12.00] | - Single yarn, of combed fibres [5205.22.00] | - Multiple (folded) or cabled yarn, of uncombed fibres [5205.31.00] | - Multiple (folded) or cabled yarn, of uncombed fibres [5205.32.00] | - Single yarn, of uncombed fibres [5206.12.00] | - Single yarn, of combed fibres [5206.21.00] | - Single yarn, of combed fibres [5206.22.00] | - Multiple (folded) or cabled yarn, of uncombed fibres [5206.31.00] | - Multiple (folded) or cabled yarn, of uncombed fibres [5206.32.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(60, 5, 'List of Textiles Chemical', NULL, '2025-06-06', '2026-06-05', 637.00, 90.00, 0.00, 547.00, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 77, 77, 'Source lines: Hydrogen Peroxide [2847.00.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(61, 1, 'List of Auxiliary Chemical', NULL, '2025-06-06', '2026-06-05', 547.00, 218.38, 0.00, 0.00, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 79, 128, 'Source lines: Other surface-active preparations, washing preparations [3402.49.90] | Textile Finishing Agent (Softner) [3809.91.00] | Silicones in primary forms (Silicones Softner) [3910.00.00] | Washing & Cleaning Preparations /Surface active preparations /Wetting Agents [3402.90.90] | Detergents [3402.90.10] | Washing & Cleaning Preparations /Surface active preparations /Leveling Agents [3402.90.90] | Other Chemical, Chemical preparations, Chemical products [3824.99.99] | Buffering agent based on Acetic [2915.21.00] | Buffering agent based on Formic acid [2915.11.00] | Non-Ionic Surface Active agent [3402.42.10] | Non-Ionic Surface Active agent [3402.42.90] | Washing & Cleaning Preparations /Surface active preparations / Dispersing and leveling agent for polyester [3402.90.90] | Washing & Cleaning Preparations /Surface active preparations / Dispersing and leveling agent for Nylon [3402.90.90] | Washing & Cleaning Preparations /Surface active preparations / Dispersing and leveling Agent [3402.90.90] | Washing & Cleaning Preparations/ soaping Agents [3402.90.90] | Acrylic Polymers in primary forms [3906.90.00] | Lubricating Preparations for theTreatement Of Textile [3403.91.00] | Washing & Cleaning Preparations /Surface Active preparations/ /Washing Off Agent [3402.90.90] | Washing & Cleaning Preparations /Surface Active preparations/ Soaping /Washing Off Agent [3402.90.90] | Cationic Surface-Active Agents/Cationic Softener [3402.41.00] | Textile Finishing Agents/Non-ionic Softener [3809.91.00] | Lubricating Preparations for the Treatement Of Textile/Silicone softner [3403.91.00] | Textile Finishing Agent /Peroxide Killer [3809.91.00] | Textile Finishing Agent /Reducing Agents [3809.91.00] | Peroxoborates [2840.30.00] | Other Sulphonated, Nitrated or Nitrosated Derivatives of Hydrocarbons/Anti Reducing Agents [2904.99.00] | Textile Finishing Agent /Peroxide Stabilizer [3809.91.00] | Zinc Oxide; Zinc Peroxide [2817.00.00] | Sodium Hydroxide In Aqueous Solution (Soda Lye Or Liquid Soda) [2815.12.00] | Sodium carbonate / Disodium carbonate/ Soda Ash [2836.20.00] | Potassium Hydroxide (Caustic Potash) [2815.20.00] | Hydrogen Chloride (Hydrochloric Acid) [2806.10.00] | Oxalic Acid, Its Salts And Esters [2917.11.00] | Formic Acid [2915.11.00] | Textile Finishing Agent /Oxidizing Agent [3809.91.00] | Aluminium Chloride [2827.32.00] | Ion-Exchangers Based On Polymers [3914.00.00] | chemical products and preparations of the chemical or allied industries/Chemicals for Effluents treatment-De colour (Antiscaling Compound/Preparation) [3824.99.99] | Activated Natural Mineral Products [3802.90.00] | Glycerol [2905.45.00] | Calcium Chloride [2827.20.00] | Sulphates; alums; peroxosulphates /persulphates [2833.29.90] | Sodium Acetate [2915.29.10] | Commercial Calcium Hypochlonate and Other Calcium Hypochlonates â€“Bleaching Powder [2828.10.00] | Alginic acid, its salts and esters [3913.10.00] | Natural and modified natural polymers, in primary forms-Sodium Alginate [3913.90.00] | Flame Retardants [2931.90.00] | Defomaing agent [3402.49.10] | Other Organic surface-active agents [3402.39.00]', '2026-04-26 05:14:06', '2026-05-13 09:51:25'),
(62, 1, 'List of Sizing Chemical', NULL, '2025-06-06', '2026-06-05', 783.00, 355.50, 0.00, 427.50, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 130, 136, 'Source lines: Dextrin and other modified starches [3505.10.00] | Maize (corn) starch [1108.12.00] | Manioc (cassava) starch [1108.14.00] | Other starches [1108.19.00] | Tapioca and substitutes therefor prepared from starch, in the form of flakes, grains, pearls, siftings or in similar forms. [1903.00.00] | Polyvinyl Alcohol, Whether Or Not Containing Unhydrolysed Acetate Groups/PVA-217 PK [3905.30.00] | Artificial waxes and prepared waxes [3404.90.90]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(63, 1, 'SALT', NULL, '2025-06-06', '2026-06-05', 2396.00, 1161.60, 0.00, 1234.40, 'NTTML', 'Bonded', 'Bonded', NULL, 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 138, 144, 'Source lines: Sodium Sulphates (Excl. Disodium Sulphate-Glauberâ€™s Salt [2833.19.00] | Disodium Sulphate/ Disodium Sulphate Anhydrous [2833.11.00] | Dithionites And Sulphoxylates Of Sodium-(Sodium Hydrosulfite) [2831.10.00] | Disodium carbonate [2836.20.00] | Sodium Hydrogencarbonate (Sodium Bicarbonate) [2836.30.00] | Aluminium Chloride [2827.32.00] | Calcium Chloride [2827.20.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(64, 17, 'Gray Woven Fabrics', NULL, '2025-06-06', '2026-06-05', 0.00, 0.00, 0.00, 0.00, 'NTTML', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 163, 163, 'Quota note: AS per Sales Contract & UP\nSource lines: Floor coverings of felt, not tufted or flocked Of other textile materials nes, [5801.90.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31'),
(65, 2, 'Fabrics', NULL, '2025-06-06', '2026-06-05', 0.00, 0.00, 0.00, 0.00, 'NTTML', 'Bonded', 'Bonded', 'Bonded', 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx', 'Stock Report-2025-2026', 168, 168, 'Quota note: AS per Sales Contract & UP\nSource lines: Fleece Fabrics / Knitted or crocheted fabrics of a [6003.30.00]', '2026-04-26 05:14:06', '2026-04-26 05:16:31');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `raw_materials`
--
ALTER TABLE `raw_materials`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_rm_description` (`description`(50));

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `raw_materials`
--
ALTER TABLE `raw_materials`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=66;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
